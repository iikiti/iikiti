<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Controller\Api;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Communications\Entity\CommWebhookEvent;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Mail\HubEmailSender;
use iikiti\Extension\Communications\Message\ProcessDeliveryEventMessage;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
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
		private PluginActivationChecker $activationChecker,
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

		$verifier = $this->findVerifier($transport->getProvider());
		if (null === $verifier) {
			return new JsonResponse(['error' => 'Unsupported provider'], Response::HTTP_BAD_REQUEST);
		}

		$secrets = $this->secretStore->getWebhookSecrets($transport);
		try {
			$event = $verifier->verifyAndParse($request, $transport, $secrets);
		} catch (WebhookVerificationException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNAUTHORIZED);
		}

		try {
			$ingress = new CommWebhookEvent($transportId, $event->providerEventId);
			$this->entityManager->persist($ingress);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return new JsonResponse(['status' => 'duplicate'], Response::HTTP_ACCEPTED);
		}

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

		return new JsonResponse(['status' => 'accepted'], Response::HTTP_ACCEPTED);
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
