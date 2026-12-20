<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;
use iikiti\Extension\EcommerceShippingCarriers\Message\ProcessShippingWebhookMessage;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierAdapterRegistry;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierCredentialResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceShippingCarriersBundle::PLUGIN_SLUG)]
final class ShippingWebhookController extends AbstractController
{
	public function __construct(
		private readonly CarrierAdapterRegistry $adapterRegistry,
		private readonly CarrierCredentialResolver $credentialResolver,
		private readonly EntityManagerInterface $entityManager,
		private readonly MessageBusInterface $messageBus,
		#[Autowire(service: 'limiter.ecommerce_shipping_webhook')]
		private readonly RateLimiterFactory $webhookLimiter,
	) {
	}

	#[Route('/api/ecommerce/webhooks/shipping/{carrierCode}', name: 'api_ecommerce_shipping_webhook', methods: ['POST'])]
	public function ingest(string $carrierCode, Request $request): Response
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return $this->json(['error' => 'Site context required.'], 400);
		}

		// Rate-limit by site+IP BEFORE looking up untrusted carrierCode to prevent cache key flooding.
		if (!$this->webhookLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$normCarrier = strtolower(trim($carrierCode));
		$adapter = $this->adapterRegistry->get($normCarrier, $site);
		if (null === $adapter) {
			return $this->json(['error' => 'Unsupported or inactive shipping carrier.'], 400);
		}

		$signingSecrets = $this->credentialResolver->resolveWebhookSecrets($site, $normCarrier);
		if ([] === $signingSecrets || !$adapter->verifyWebhookRequest($request, $signingSecrets)) {
			return $this->json(['error' => 'Invalid webhook signature.'], 400);
		}

		$batch = $adapter->normalizeWebhook($request);
		if (null === $batch || [] === $batch->events) {
			return $this->json(['error' => 'Malformed webhook payload.'], 400);
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$receivedAt = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$accepted = 0;
		$duplicates = 0;

		foreach ($batch->events as $event) {
			$insertedId = $conn->fetchOne(
				sprintf(
					'INSERT INTO %s.ecommerce_shipping_tracking_events (site_id, carrier_code, tracking_number, external_event_id, status, raw_status, message, location, occurred_at, received_at) VALUES (:siteId, :carrierCode, :trackingNumber, :externalEventId, :status, :rawStatus, :message, :location, :occurredAt, :receivedAt) ON CONFLICT (site_id, carrier_code, external_event_id) DO NOTHING RETURNING id',
					$qSchema,
				),
				[
					'siteId' => $siteId,
					'carrierCode' => substr($normCarrier, 0, 64),
					'trackingNumber' => substr(trim($event->trackingNumber), 0, 191),
					'externalEventId' => substr(trim($event->externalEventId), 0, 191),
					'status' => substr(strtolower(trim($event->status)), 0, 32),
					'rawStatus' => null !== $event->rawStatus ? mb_substr($event->rawStatus, 0, 128) : null,
					'message' => null !== $event->message ? mb_substr($event->message, 0, 255) : null,
					'location' => null !== $event->location ? mb_substr($event->location, 0, 191) : null,
					'occurredAt' => $event->occurredAt->format('Y-m-d H:i:s'),
					'receivedAt' => $receivedAt,
				],
			);
			if (false === $insertedId) {
				++$duplicates;
				continue;
			}
			$this->messageBus->dispatch(new ProcessShippingWebhookMessage($siteId, $normCarrier, $event->externalEventId));
			++$accepted;
		}

		if (null !== $batch->ackBody) {
			return new Response($batch->ackBody, $batch->ackStatus, ['Content-Type' => 'text/plain; charset=UTF-8']);
		}

		if (0 === $accepted && $duplicates > 0) {
			return $this->json(['status' => 'duplicate'], 202);
		}

		return $this->json(['status' => 'accepted', 'accepted' => $accepted, 'duplicates' => $duplicates], $batch->ackStatus);
	}
}
