<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Connector;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Connectors\ConnectorConflictResolver;
use iikiti\CMS\Connectors\ConnectorDeliveryResult;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorSyncLoopGuard;
use iikiti\CMS\Connectors\ConnectorSyncSummary;
use iikiti\CMS\Connectors\ConnectorTestResult;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Connectors\Event\ConnectorInboundRecordSyncedEvent;
use iikiti\CMS\Connectors\InboundWebhookVerificationResult;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\ConnectorEntityLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Repository\ConnectorEntityLinkRepository;
use iikiti\Extension\ConnectorHubSpot\Client\HubSpotClientAdapterInterface;
use iikiti\Extension\ConnectorHubSpot\ConnectedAccounts\HubSpotConnectedAccountProvider;
use iikiti\Extension\ConnectorHubSpot\ConnectorHubSpotBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class HubSpotCrmConnector implements CrmSyncConnectorInterface
{
	public const KEY = 'hubspot';
	private const ALLOWED_INBOUND_FIELDS = ['firstname', 'lastname', 'company', 'phone', 'lifecyclestage', 'hs_lead_status'];

	public function __construct(
		private HubSpotClientAdapterInterface $client,
		private ConnectedAccountTokenManager $tokenManager,
		private ConnectorEntityLinkRepository $links,
		private ConnectorSyncLoopGuard $loopGuard,
		private ConnectorConflictResolver $conflictResolver,
		private EntityManagerInterface $entityManager,
		private ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorHubSpotBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'HubSpot CRM';
	}

	#[\Override]
	public function getCategory(): string
	{
		return ConnectorBinding::CATEGORY_CRM;
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return HubSpotConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getSupportedDirections(): array
	{
		return [ConnectorBinding::DIRECTION_OUTBOUND, ConnectorBinding::DIRECTION_INBOUND, ConnectorBinding::DIRECTION_BIDIRECTIONAL];
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'pipelineId' => ['type' => 'string', 'label' => 'Deal Pipeline ID', 'required' => false],
			'conflictPolicy' => ['type' => 'string', 'label' => 'Conflict Policy (newest_wins|iikiti_wins|remote_wins)', 'required' => false],
		];
	}

	#[\Override]
	public function pushRecord(ConnectorBinding $binding, ConnectedAccount $account, string $eventKey, array $record): ConnectorDeliveryResult
	{
		$email = is_string($record['email'] ?? null) ? strtolower(trim($record['email'])) : '';
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return new ConnectorDeliveryResult(success: false, error: 'Valid email is required for HubSpot contact sync.');
		}
		$localId = is_scalar($record['localId'] ?? null) ? (string) $record['localId'] : $email;
		if ($this->loopGuard->isOutboundSuppressed($binding->getSiteId(), self::KEY, 'contact', $localId)) {
			return new ConnectorDeliveryResult(success: true, httpStatus: 204);
		}

		$properties = [];
		foreach (['firstname', 'lastname', 'company', 'phone'] as $prop) {
			if (is_scalar($record[$prop] ?? null) && '' !== trim((string) $record[$prop])) {
				$properties[$prop] = trim((string) $record[$prop]);
			}
		}

		$hash = $this->loopGuard->computeHash(array_merge(['email' => $email], $properties));
		$link = $this->links->findByLocal($binding->getSiteId(), self::KEY, 'contact', $localId, 'hubspot_contact');
		if ($link instanceof ConnectorEntityLink && $this->loopGuard->isUnchanged($link->getLastLocalHash(), $hash)) {
			return new ConnectorDeliveryResult(success: true, httpStatus: 204, externalId: $link->getExternalEntityId());
		}

		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->upsertContact($token, $email, $properties, $link?->getExternalEntityId());
			if ($res['ok'] && is_string($res['id']) && '' !== $res['id']) {
				if (!$link instanceof ConnectorEntityLink) {
					$link = new ConnectorEntityLink($binding->getSiteId(), $this->getPluginSlug(), self::KEY, 'contact', $localId, 'hubspot_contact', $res['id']);
					$this->entityManager->persist($link);
				} else {
					$link->setExternalEntityId($res['id']);
				}
				$link->setLastLocalHash($hash)->setSyncState(ConnectorEntityLink::STATE_SYNCED);
				$this->entityManager->flush();
			}

			return new ConnectorDeliveryResult(
				success: $res['ok'],
				httpStatus: $res['status'],
				externalId: $res['id'],
				error: $res['error'],
				retryable: !$res['ok'] && ($res['status'] >= 500 || 429 === $res['status']),
			);
		} catch (\Throwable $e) {
			return new ConnectorDeliveryResult(success: false, error: $e->getMessage(), retryable: true);
		}
	}

	#[\Override]
	public function verifyInboundWebhook(Request $request, ConnectorBinding $binding, #[\SensitiveParameter] string $signingSecret): InboundWebhookVerificationResult
	{
		$signature = $request->headers->get('X-HubSpot-Signature-v3', '');
		$timestamp = $request->headers->get('X-HubSpot-Request-Timestamp', '');
		if ('' === $signature || '' === $timestamp || !ctype_digit($timestamp)) {
			return InboundWebhookVerificationResult::invalid('Missing HubSpot v3 signature or timestamp.');
		}
		if (abs(time() - (int) ((int) $timestamp / 1000)) > 300) {
			return InboundWebhookVerificationResult::invalid('HubSpot webhook timestamp outside 5-minute replay window.');
		}

		$rawContent = $request->getContent();
		$source = $request->getMethod().$request->getUri().$rawContent.$timestamp;
		$expected = base64_encode(hash_hmac('sha256', $source, $signingSecret, true));
		if (!hash_equals($expected, $signature)) {
			return InboundWebhookVerificationResult::invalid('Invalid HubSpot v3 webhook signature.');
		}

		$idempotencyKey = hash('sha256', $timestamp.':'.$rawContent);

		return InboundWebhookVerificationResult::accepted($idempotencyKey, 'hubspot.webhook');
	}

	#[\Override]
	public function processInboundWebhook(ConnectorBinding $binding, ConnectedAccount $account, array $payload): ConnectorSyncSummary
	{
		/** @var list<mixed> $events */
		$events = isset($payload['objectId']) ? [$payload] : array_values($payload);
		$externalIds = [];
		foreach ($events as $item) {
			if (is_array($item) && is_scalar($item['objectId'] ?? null)) {
				$externalIds[] = (string) $item['objectId'];
			}
		}
		$linkMap = $this->links->findMapByExternalIds($binding->getSiteId(), self::KEY, 'hubspot_contact', $externalIds);

		$processed = 0;
		$updated = 0;
		$skipped = 0;
		$policy = is_string($binding->getConfigJson()['conflictPolicy'] ?? null) ?
			$binding->getConfigJson()['conflictPolicy'] :
			ConnectorConflictResolver::POLICY_NEWEST_WINS;

		foreach ($events as $item) {
			if (!is_array($item) || !is_scalar($item['objectId'] ?? null)) {
				continue;
			}
			++$processed;
			$externalId = (string) $item['objectId'];
			$propName = is_string($item['propertyName'] ?? null) ? $item['propertyName'] : '';
			if ('' !== $propName && !in_array($propName, self::ALLOWED_INBOUND_FIELDS, true)) {
				++$skipped;
				continue;
			}
			$link = $linkMap[$externalId] ?? null;
			if (!$link instanceof ConnectorEntityLink) {
				++$skipped;
				continue;
			}
			$remoteUpdated = is_numeric($item['occurredAt'] ?? null) ?
				new \DateTimeImmutable('@'.(int) ((int) $item['occurredAt'] / 1000)) :
				null;
			if (!$this->conflictResolver->shouldApplyRemoteUpdate($policy, $link->getLastSyncedAt(), $remoteUpdated)) {
				++$skipped;
				continue;
			}
			$extHash = $this->loopGuard->computeHash(['objectId' => $externalId, 'propertyName' => $propName, 'propertyValue' => $item['propertyValue'] ?? null]);
			if ($this->loopGuard->isUnchanged($link->getExternalVersionHash(), $extHash)) {
				++$skipped;
				continue;
			}
			$this->loopGuard->suppressOutbound($binding->getSiteId(), self::KEY, $link->getLocalEntityType(), $link->getLocalEntityId());
			$link->setExternalVersionHash($extHash)->setSyncState(ConnectorEntityLink::STATE_SYNCED);
			if ('' !== $propName && is_scalar($item['propertyValue'] ?? null)) {
				$this->eventDispatcher?->dispatch(new ConnectorInboundRecordSyncedEvent(
					$binding->getSiteId(),
					self::KEY,
					$link->getLocalEntityType(),
					$link->getLocalEntityId(),
					$externalId,
					[$propName => (string) $item['propertyValue']],
				));
			}
			++$updated;
		}
		if ($updated > 0) {
			$this->entityManager->flush();
		}

		return new ConnectorSyncSummary(processed: $processed, updated: $updated, skipped: $skipped);
	}

	#[\Override]
	public function pollInboundChanges(ConnectorBinding $binding, ConnectedAccount $account, ?\DateTimeImmutable $since): ConnectorSyncSummary
	{
		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$contacts = $this->client->searchModifiedContacts($token, $since);
			$updated = 0;
			$skipped = 0;
			foreach ($contacts as $contact) {
				$link = $this->links->findByExternal($binding->getSiteId(), self::KEY, 'hubspot_contact', $contact['id']);
				if (!$link instanceof ConnectorEntityLink) {
					++$skipped;
					continue;
				}
				$allowedProps = array_intersect_key($contact['properties'], array_flip(self::ALLOWED_INBOUND_FIELDS));
				$extHash = $this->loopGuard->computeHash($allowedProps);
				if ($this->loopGuard->isUnchanged($link->getExternalVersionHash(), $extHash)) {
					++$skipped;
					continue;
				}
				$this->loopGuard->suppressOutbound($binding->getSiteId(), self::KEY, $link->getLocalEntityType(), $link->getLocalEntityId());
				$link->setExternalVersionHash($extHash)->setSyncState(ConnectorEntityLink::STATE_SYNCED);
				++$updated;
			}
			if ($updated > 0) {
				$this->entityManager->flush();
			}

			return new ConnectorSyncSummary(processed: count($contacts), updated: $updated, skipped: $skipped);
		} catch (\Throwable $e) {
			return new ConnectorSyncSummary(errors: 1, lastError: ConnectorErrorSanitizer::sanitize($e->getMessage(), 'HubSpot polling failed.'));
		}
	}

	#[\Override]
	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult
	{
		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->testAuth($token);

			return new ConnectorTestResult($res['ok'], $res['message'], $res['status']);
		} catch (\Throwable $e) {
			return new ConnectorTestResult(false, $e->getMessage());
		}
	}
}
