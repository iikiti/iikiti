<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountUsageTracker;
use iikiti\CMS\Connectors\AccountingSyncConnectorInterface;
use iikiti\CMS\Connectors\ConnectorAuditActionProvider;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorRegistry;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\ConnectorSyncEventRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[Route('/api/admin/connectors')]
final class ConnectorAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly ConnectorRegistry $connectors,
		private readonly ConnectorBindingRepository $bindings,
		private readonly ConnectorSyncEventRepository $syncEvents,
		private readonly ConnectedAccountRepository $accounts,
		private readonly SiteRepository $sites,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ConnectedAccountUsageTracker $usageTracker,
		private readonly SecretsApi $secretsApi,
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SudoModeGuard $sudoMode,
		private readonly AuditRecorder $auditRecorder,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_connectors_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listConnectors(): JsonResponse
	{
		$items = [];
		foreach ($this->connectors->all() as $connector) {
			$items[] = [
				'key' => $connector->getKey(),
				'pluginSlug' => $connector->getPluginSlug(),
				'label' => $connector->getLabel(),
				'category' => $connector->getCategory(),
				'connectedAccountProviderKey' => $connector->getConnectedAccountProviderKey(),
				'supportedDirections' => $connector->getSupportedDirections(),
				'configSchema' => $connector->getConfigSchema(),
			];
		}

		return $this->json(['connectors' => $items]);
	}

	#[Route('/bindings', name: 'api_admin_connectors_bindings_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listBindings(Request $request): JsonResponse
	{
		$siteId = $request->query->getInt('siteId', 0);
		if ($siteId <= 0 || !$this->canManageSiteId($siteId)) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}
		$connectorKey = $request->query->getString('connectorKey');
		$rows = $this->bindings->findBySite($siteId, '' !== $connectorKey ? $connectorKey : null);

		return $this->json([
			'bindings' => array_map(static fn (ConnectorBinding $b): array => $b->toArray(), $rows),
		]);
	}

	#[Route('/bindings', name: 'api_admin_connectors_bindings_create', methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function createBinding(Request $request): JsonResponse
	{
		$payload = $this->decodeJson($request);
		$siteId = is_numeric($payload['siteId'] ?? null) ? (int) $payload['siteId'] : 0;
		if ($siteId <= 0 || !$this->canManageSiteId($siteId)) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}

		$connectorKey = is_string($payload['connectorKey'] ?? null) ? trim($payload['connectorKey']) : '';
		$name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
		$accountId = is_numeric($payload['connectedAccountId'] ?? null) ? (int) $payload['connectedAccountId'] : 0;
		$direction = is_string($payload['direction'] ?? null) ? trim($payload['direction']) : ConnectorBinding::DIRECTION_OUTBOUND;

		if ('' === $connectorKey || !$this->connectors->has($connectorKey)) {
			return $this->json(['error' => 'Unknown connector key.'], Response::HTTP_BAD_REQUEST);
		}
		if ('' === $name) {
			return $this->json(['error' => 'Binding name is required.'], Response::HTTP_BAD_REQUEST);
		}
		$connector = $this->connectors->get($connectorKey);
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite($connector->getPluginSlug(), $site)) {
			return $this->json(['error' => 'Connector plugin is not active for this site.'], Response::HTTP_BAD_REQUEST);
		}
		if (!in_array($direction, $connector->getSupportedDirections(), true)) {
			return $this->json(['error' => 'Unsupported sync direction for this connector.'], Response::HTTP_BAD_REQUEST);
		}

		$account = $this->accounts->find($accountId);
		if (!$account instanceof ConnectedAccount || $account->getProvider() !== $connector->getConnectedAccountProviderKey()) {
			return $this->json(['error' => 'Connected Account does not match this connector provider.'], Response::HTTP_BAD_REQUEST);
		}
		if (in_array($account->getStatus(), [ConnectedAccount::STATUS_EXPIRED, ConnectedAccount::STATUS_ERROR], true)) {
			return $this->json(['error' => 'Connected Account is expired or in an error state. Reconnect it first.'], Response::HTTP_BAD_REQUEST);
		}

		$webhookSecret = is_string($payload['webhookSecret'] ?? null) ? trim($payload['webhookSecret']) : '';
		if ('' !== $webhookSecret) {
			if (strlen($webhookSecret) < 16) {
				return $this->json(['error' => 'Webhook signing secret must be at least 16 characters.'], Response::HTTP_BAD_REQUEST);
			}
			$this->sudoMode->requireRecentAuthentication();
		}

		$binding = new ConnectorBinding(
			$siteId,
			$connector->getPluginSlug(),
			$connectorKey,
			(int) $account->getId(),
			$connector->getCategory(),
			$name,
			$direction,
		);
		$binding->setEnabled(filter_var($payload['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN));
		if (is_array($payload['config'] ?? null)) {
			$binding->setConfigJson($payload['config']);
		}
		if (is_array($payload['fieldMapping'] ?? null)) {
			$mapping = [];
			foreach ($payload['fieldMapping'] as $k => $v) {
				if (is_string($k) && is_string($v)) {
					$mapping[$k] = $v;
				}
			}
			$binding->setFieldMappingJson($mapping);
		}

		$this->entityManager->persist($binding);
		$this->entityManager->flush();

		if ('' !== $webhookSecret) {
			$this->secretsApi->set($account, $binding->getWebhookSecretKey(), $webhookSecret);
			$this->entityManager->flush();
		}

		$this->usageTracker->recordUsage(
			accountId: (int) $account->getId(),
			siteLinkId: null,
			siteId: $siteId,
			consumerPlugin: $connector->getPluginSlug(),
			consumerType: 'connector_binding',
			consumerId: (string) $binding->getId(),
			consumerLabel: $binding->getName(),
			purpose: sprintf('%s (%s)', $connector->getLabel(), $binding->getDirection()),
		);

		$this->auditRecorder->record(
			summary: sprintf('Created connector binding "%s" (%s)', $binding->getName(), $connectorKey),
			action: ConnectorAuditActionProvider::BINDING_CREATED,
			objectType: 'connector_binding',
			objectId: (int) $binding->getId(),
			siteId: $siteId,
			details: ['connector' => $connectorKey, 'direction' => $direction],
		);

		return $this->json(['binding' => $binding->toArray()], Response::HTTP_CREATED);
	}

	#[Route('/bindings/{id}', name: 'api_admin_connectors_bindings_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function updateBinding(int $id, Request $request): JsonResponse
	{
		$binding = $this->bindings->find($id);
		if (!$binding instanceof ConnectorBinding) {
			return $this->json(['error' => 'Connector binding not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->canManageSiteId($binding->getSiteId())) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		if (is_string($payload['name'] ?? null) && '' !== trim($payload['name'])) {
			$binding->setName($payload['name']);
		}
		if (array_key_exists('enabled', $payload)) {
			$binding->setEnabled(filter_var($payload['enabled'], FILTER_VALIDATE_BOOLEAN));
		}
		if (is_string($payload['direction'] ?? null) && $this->connectors->has($binding->getConnectorKey())) {
			$dir = trim($payload['direction']);
			if (!in_array($dir, $this->connectors->get($binding->getConnectorKey())->getSupportedDirections(), true)) {
				return $this->json(['error' => 'Unsupported sync direction for this connector.'], Response::HTTP_BAD_REQUEST);
			}
			$binding->setDirection($dir);
		}
		if (is_array($payload['config'] ?? null)) {
			$binding->setConfigJson($payload['config']);
		}
		if (is_array($payload['fieldMapping'] ?? null)) {
			$mapping = [];
			foreach ($payload['fieldMapping'] as $k => $v) {
				if (is_string($k) && is_string($v)) {
					$mapping[$k] = $v;
				}
			}
			$binding->setFieldMappingJson($mapping);
		}

		if (is_string($payload['webhookSecret'] ?? null) && '' !== trim($payload['webhookSecret'])) {
			$secret = trim($payload['webhookSecret']);
			if (strlen($secret) < 16) {
				return $this->json(['error' => 'Webhook signing secret must be at least 16 characters.'], Response::HTTP_BAD_REQUEST);
			}
			$this->sudoMode->requireRecentAuthentication();
			$account = $this->accounts->find($binding->getConnectedAccountId());
			if ($account instanceof ConnectedAccount) {
				$this->secretsApi->set($account, $binding->getWebhookSecretKey(), $secret);
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated connector binding "%s" (#%d)', $binding->getName(), (int) $binding->getId()),
			action: ConnectorAuditActionProvider::BINDING_UPDATED,
			objectType: 'connector_binding',
			objectId: (int) $binding->getId(),
			siteId: $binding->getSiteId(),
		);

		return $this->json(['binding' => $binding->toArray()]);
	}

	#[Route('/bindings/{id}', name: 'api_admin_connectors_bindings_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function deleteBinding(int $id): JsonResponse
	{
		$binding = $this->bindings->find($id);
		if (!$binding instanceof ConnectorBinding) {
			return $this->json(['error' => 'Connector binding not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->canManageSiteId($binding->getSiteId())) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}

		$account = $this->accounts->find($binding->getConnectedAccountId());
		if ($account instanceof ConnectedAccount && $this->secretsApi->has($account, $binding->getWebhookSecretKey())) {
			$this->sudoMode->requireRecentAuthentication();
			$this->secretsApi->delete($account, $binding->getWebhookSecretKey());
		}

		$siteId = $binding->getSiteId();
		$pluginSlug = $binding->getPluginSlug();
		$name = $binding->getName();

		$this->entityManager->remove($binding);
		$this->entityManager->flush();

		$this->usageTracker->removeUsage($pluginSlug, 'connector_binding', (string) $id);
		$this->auditRecorder->record(
			summary: sprintf('Deleted connector binding "%s" (#%d)', $name, $id),
			action: ConnectorAuditActionProvider::BINDING_DELETED,
			objectType: 'connector_binding',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/bindings/{id}/test', name: 'api_admin_connectors_bindings_test', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function testBinding(int $id): JsonResponse
	{
		$binding = $this->bindings->find($id);
		if (!$binding instanceof ConnectorBinding) {
			return $this->json(['error' => 'Connector binding not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->canManageSiteId($binding->getSiteId())) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->connectors->has($binding->getConnectorKey())) {
			return $this->json(['error' => 'Connector plugin is not registered.'], Response::HTTP_BAD_REQUEST);
		}
		$account = $this->accounts->find($binding->getConnectedAccountId());
		if (!$account instanceof ConnectedAccount) {
			return $this->json(['error' => 'Connected Account not found.'], Response::HTTP_BAD_REQUEST);
		}

		$result = $this->connectors->get($binding->getConnectorKey())->testConnection($binding, $account);

		return $this->json([
			'ok' => $result->ok,
			'message' => ConnectorErrorSanitizer::sanitize($result->message, 'Connection test completed.'),
			'httpStatus' => $result->httpStatus,
		], $result->ok ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY);
	}

	#[Route('/bindings/{id}/sync', name: 'api_admin_connectors_bindings_sync', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function triggerSync(int $id): JsonResponse
	{
		$binding = $this->bindings->find($id);
		if (!$binding instanceof ConnectorBinding) {
			return $this->json(['error' => 'Connector binding not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->canManageSiteId($binding->getSiteId())) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->connectors->has($binding->getConnectorKey())) {
			return $this->json(['error' => 'Connector plugin is not registered.'], Response::HTTP_BAD_REQUEST);
		}
		$account = $this->accounts->find($binding->getConnectedAccountId());
		if (!$account instanceof ConnectedAccount) {
			return $this->json(['error' => 'Connected Account not found.'], Response::HTTP_BAD_REQUEST);
		}

		$connector = $this->connectors->get($binding->getConnectorKey());
		$summary = match (true) {
			$connector instanceof CrmSyncConnectorInterface => $connector->pollInboundChanges($binding, $account, $binding->getLastSyncAt()),
			$connector instanceof AccountingSyncConnectorInterface => $connector->pollInboundChanges($binding, $account, $binding->getLastSyncAt()),
			default => null,
		};
		if (null === $summary) {
			return $this->json(['error' => 'This connector does not support inbound polling sync.'], Response::HTTP_BAD_REQUEST);
		}

		$binding->recordSyncResult(0 === $summary->errors ? 'succeeded' : 'failed', $summary->lastError);
		$this->entityManager->flush();

		return $this->json([
			'processed' => $summary->processed,
			'updated' => $summary->updated,
			'skipped' => $summary->skipped,
			'errors' => $summary->errors,
			'lastError' => $summary->lastError,
		]);
	}

	#[Route('/events', name: 'api_admin_connectors_events_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listEvents(Request $request): JsonResponse
	{
		$siteId = $request->query->getInt('siteId', 0);
		if ($siteId <= 0 || !$this->canManageSiteId($siteId)) {
			return $this->json(['error' => 'Site access denied.'], Response::HTTP_FORBIDDEN);
		}
		$connectorKey = $request->query->getString('connectorKey');
		$limit = $request->query->getInt('limit', 50);
		$rows = $this->syncEvents->findRecentBySite($siteId, '' !== $connectorKey ? $connectorKey : null, $limit);

		return $this->json([
			'events' => array_map(static fn ($e): array => $e->toArray(), $rows),
		]);
	}

	private function canManageSiteId(int $siteId): bool
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return false;
		}
		$site = $this->sites->find($siteId);

		return $site instanceof Site && $this->siteAccessPolicy->canManageSite($user, $site);
	}

	/** @return array<string,mixed> */
	private function decodeJson(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);

			return is_array($decoded) ? $decoded : [];
		} catch (\JsonException) {
			return [];
		}
	}
}
