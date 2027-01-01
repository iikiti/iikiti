<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\AccountingSyncConnectorInterface;
use iikiti\CMS\Connectors\ConnectorAuditActionProvider;
use iikiti\CMS\Connectors\ConnectorRegistry;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Connectors\Message\ProcessConnectorInboundWebhookMessage;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\ConnectorSyncEvent;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\ConnectorSyncEventRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fail-closed public ingress for inbound CRM & Accounting webhooks.
 * Enforces payload size cap, per-IP+binding rate limiting, site-scoped plugin
 * activation, cryptographic vendor signature, and atomic DBAL idempotency.
 */
#[AsController]
final readonly class PublicConnectorWebhookController
{
	public const MAX_BODY_BYTES = 524288; // 512 KB
	private const RATE_LIMIT_MAX_PER_MINUTE = 120;

	public function __construct(
		private ConnectorRegistry $connectors,
		private ConnectorBindingRepository $bindings,
		private ConnectedAccountRepository $accounts,
		private SiteRepository $sites,
		private ConnectorSyncEventRepository $syncEvents,
		private PluginActivationChecker $activationChecker,
		private SecretsApi $secretsApi,
		private MessageBusInterface $messageBus,
		private AuditRecorder $auditRecorder,
		#[Autowire(service: 'cache.app')]
		private CacheItemPoolInterface $cache,
		#[Autowire(service: 'limiter.connector_webhook')]
		private ?RateLimiterFactory $webhookLimiter = null,
	) {
	}

	#[Route(
		'/api/connectors/webhooks/{connectorKey}/{siteId}/{bindingId}',
		name: 'api_public_connector_webhook',
		methods: ['POST'],
		requirements: ['connectorKey' => '[a-z0-9_-]{2,64}', 'siteId' => '\d+', 'bindingId' => '\d+'],
	)]
	public function receive(string $connectorKey, int $siteId, int $bindingId, Request $request): Response
	{
		$rawContent = $request->getContent();
		if (strlen($rawContent) > self::MAX_BODY_BYTES) {
			return new JsonResponse(['error' => 'Webhook payload exceeds maximum allowed size.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}

		if ($this->isRateLimited($request, $bindingId)) {
			return new JsonResponse(['error' => 'Too many webhook requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		if (!$this->connectors->has($connectorKey)) {
			return new JsonResponse(['error' => 'Unknown connector.'], Response::HTTP_NOT_FOUND);
		}
		$connector = $this->connectors->get($connectorKey);
		if (!$connector instanceof CrmSyncConnectorInterface && !$connector instanceof AccountingSyncConnectorInterface) {
			return new JsonResponse(['error' => 'Connector does not accept inbound webhooks.'], Response::HTTP_NOT_FOUND);
		}
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite($connector->getPluginSlug(), $site)) {
			return new JsonResponse(['error' => 'Connector plugin is not active for this site.'], Response::HTTP_NOT_FOUND);
		}

		$binding = $this->bindings->find($bindingId);
		if (
			!$binding instanceof ConnectorBinding ||
			!$binding->isEnabled() ||
			$binding->getSiteId() !== $siteId ||
			$binding->getConnectorKey() !== $connectorKey ||
			ConnectorBinding::DIRECTION_OUTBOUND === $binding->getDirection()
		) {
			return new JsonResponse(['error' => 'Connector binding not found or disabled.'], Response::HTTP_NOT_FOUND);
		}

		$account = $this->accounts->find($binding->getConnectedAccountId());
		if (!$account instanceof ConnectedAccount) {
			return new JsonResponse(['error' => 'Connected account unavailable.'], Response::HTTP_UNAUTHORIZED);
		}

		$signingSecret = $this->secretsApi->get($account, $binding->getWebhookSecretKey());
		if (!is_string($signingSecret) || '' === $signingSecret) {
			return new JsonResponse(['error' => 'Webhook signing secret is not configured.'], Response::HTTP_UNAUTHORIZED);
		}

		$verification = $connector->verifyInboundWebhook($request, $binding, $signingSecret);
		if (!$verification->valid) {
			$this->auditRecorder->record(
				summary: sprintf('Rejected inbound webhook for connector "%s" binding #%d', $connectorKey, $bindingId),
				action: ConnectorAuditActionProvider::WEBHOOK_REJECTED,
				objectType: 'connector_binding',
				objectId: $bindingId,
				siteId: $siteId,
				actorType: 'system',
				details: ['connector' => $connectorKey, 'reason' => $verification->error ?? 'invalid_signature'],
			);

			return new JsonResponse(['error' => $verification->error ?? 'Invalid webhook signature.'], Response::HTTP_UNAUTHORIZED);
		}

		if (null !== $verification->immediateResponse) {
			return $verification->immediateResponse;
		}

		try {
			$decoded = json_decode($rawContent, true, 32, JSON_THROW_ON_ERROR);
			$payload = is_array($decoded) ? $decoded : [];
		} catch (\JsonException) {
			return new JsonResponse(['error' => 'Malformed JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$idempotencyKey = $verification->idempotencyKey ?? hash('sha256', $rawContent);
		$inserted = $this->syncEvents->insertIfAbsent(
			$siteId,
			$connector->getPluginSlug(),
			$connectorKey,
			ConnectorSyncEvent::DIRECTION_INBOUND,
			$verification->eventKey ?? 'webhook',
			$idempotencyKey,
		);
		if (!$inserted) {
			return new JsonResponse(['accepted' => true, 'duplicate' => true], Response::HTTP_ACCEPTED);
		}

		$this->messageBus->dispatch(new ProcessConnectorInboundWebhookMessage(
			bindingId: $bindingId,
			siteId: $siteId,
			connectorKey: $connectorKey,
			eventKey: $verification->eventKey ?? 'webhook',
			idempotencyKey: $idempotencyKey,
			payload: $payload,
		));

		return new JsonResponse(['accepted' => true], Response::HTTP_ACCEPTED);
	}

	private function isRateLimited(Request $request, int $bindingId): bool
	{
		$ip = $request->getClientIp() ?? 'unknown';
		if (null !== $this->webhookLimiter) {
			return !$this->webhookLimiter->create($bindingId.':'.hash('xxh128', $ip))->consume(1)->isAccepted();
		}

		$bucket = (int) floor(time() / 60);
		$key = sprintf('conn_wh_rl_%d_%s_%d', $bindingId, hash('xxh128', $ip), $bucket);
		$item = $this->cache->getItem($key);
		$count = $item->isHit() && is_int($item->get()) ? $item->get() : 0;
		if ($count >= self::RATE_LIMIT_MAX_PER_MINUTE) {
			return true;
		}
		$item->set($count + 1);
		$item->expiresAfter(65);
		$this->cache->save($item);

		return false;
	}
}
