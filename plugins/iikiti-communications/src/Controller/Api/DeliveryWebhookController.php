<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Controller\Api;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Mail\HubEmailSender;
use iikiti\Extension\Communications\Message\ProcessDeliveryEventMessage;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Transport\EmailTransportProviderRegistry;
use iikiti\Extension\Communications\Webhook\BatchDeliveryWebhookVerifierInterface;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookVerifierInterface;
use iikiti\Extension\Communications\Webhook\WebhookVerificationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Siteless bounce/complaint webhook receiver.
 * Deliberately omits class-level #[RequiresPlugin] so global (site_id=0) transports
 * and site-scoped opt-in activations check activation against the transport's own site.
 */
#[AsController]
final readonly class DeliveryWebhookController
{
	/**
	 * @param iterable<DeliveryWebhookVerifierInterface> $verifiers
	 */
	public function __construct(
		private EmailTransportRepository $transportRepository,
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private PluginActivationChecker $activationChecker,
		private EmailTransportProviderRegistry $providerRegistry,
		private CommunicationsSecretStore $secretStore,
		private MessageBusInterface $messageBus,
		#[Autowire(service: 'limiter.communications_webhook')]
		private RateLimiterFactory $webhookLimiter,
		#[AutowireIterator('iikiti.communications.webhook_verifier')]
		private iterable $verifiers = [],
	) {
	}

	#[Route('/api/communications/webhooks/{transportId<\d+>}', name: 'api_communications_delivery_webhook', methods: ['POST'])]
	public function receive(int $transportId, Request $request): JsonResponse
	{
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->webhookLimiter->create($ip)->consume(1)->isAccepted()) {
			return new JsonResponse(['error' => 'Too many requests'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$transport = $this->transportRepository->find($transportId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$transport instanceof EmailTransport || !$transport->isEnabled()) {
			return new JsonResponse(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$transportSiteId = (int) $transport->getSiteId();
		if (!$this->isPluginActiveForTransport($transportSiteId)) {
			return new JsonResponse(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->providerRegistry->isActiveForSite($transport->getProvider(), $transportSiteId)) {
			return new JsonResponse(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$verifier = $this->findVerifier($transport->getProvider());
		if (null === $verifier) {
			return new JsonResponse(['error' => 'Unsupported provider'], Response::HTTP_BAD_REQUEST);
		}

		$secrets = $this->secretStore->getWebhookSecrets($transport);
		try {
			$events = $verifier instanceof BatchDeliveryWebhookVerifierInterface ?
				$verifier->verifyAndParseBatch($request, $transport, $secrets) :
				[$verifier->verifyAndParse($request, $transport, $secrets)];
		} catch (WebhookVerificationException) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		if ([] === $events) {
			return new JsonResponse(['status' => 'ignored'], Response::HTTP_ACCEPTED);
		}

		$webhookTable = $this->tableNames->resolve('comm_webhook_events');
		$accepted = 0;
		$duplicates = 0;

		foreach ($events as $event) {
			// Atomic DBAL insert so duplicate events in a batch never close Doctrine's EntityManager.
			$inserted = $this->connection->fetchOne(
				sprintf(
					'INSERT INTO %s (transport_id, provider_event_id, status, received_at)
					 VALUES (:tid, :eid, :status, NOW())
					 ON CONFLICT (transport_id, provider_event_id) DO NOTHING
					 RETURNING id',
					$webhookTable,
				),
				[
					'tid' => $transportId,
					'eid' => $event->providerEventId,
					'status' => 'received',
				],
			);

			if (false === $inserted || null === $inserted) {
				++$duplicates;
				continue;
			}

			++$accepted;
			$this->messageBus->dispatch(new ProcessDeliveryEventMessage(
				transportId: $transportId,
				transportSiteId: $transportSiteId,
				providerEventId: $event->providerEventId,
				eventType: $event->eventType,
				providerMessageId: $event->providerMessageId,
				recipientEmail: $event->recipientEmail,
				occurredAtTimestamp: $event->occurredAt->getTimestamp(),
				meta: $event->meta,
			));
		}

		if (0 === $accepted && $duplicates > 0) {
			return new JsonResponse(['status' => 'duplicate', 'duplicates' => $duplicates], Response::HTTP_ACCEPTED);
		}

		return new JsonResponse(['status' => 'accepted', 'accepted' => $accepted, 'duplicates' => $duplicates], Response::HTTP_ACCEPTED);
	}

	private function isPluginActiveForTransport(int $siteId): bool
	{
		if (0 === $siteId) {
			return $this->activationChecker->isActiveForApplication(HubEmailSender::PLUGIN_SLUG);
		}
		$site = $this->entityManager->find(Site::class, $siteId);

		return $site instanceof Site && $this->activationChecker->isActiveForSite(HubEmailSender::PLUGIN_SLUG, $site);
	}

	private function findVerifier(string $provider): ?DeliveryWebhookVerifierInterface
	{
		foreach ($this->verifiers as $verifier) {
			if ($verifier->supportsProvider($provider)) {
				return $verifier;
			}
		}

		return null;
	}
}
