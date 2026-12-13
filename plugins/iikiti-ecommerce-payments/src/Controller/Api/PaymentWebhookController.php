<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookBatch;
use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookEvent;
use iikiti\Extension\EcommercePayments\Contract\WebhookEventNormalizerInterface;
use iikiti\Extension\EcommercePayments\Contract\WebhookSignatureVerifierInterface;
use iikiti\Extension\EcommercePayments\EcommercePaymentsBundle;
use iikiti\Extension\EcommercePayments\Entity\PaymentWebhookEvent;
use iikiti\Extension\EcommercePayments\Message\ProcessPaymentWebhookMessage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommercePaymentsBundle::PLUGIN_SLUG)]
final class PaymentWebhookController extends AbstractController
{
	/** @var array<string, WebhookSignatureVerifierInterface> */
	private array $verifiers = [];

	/** @var array<string, WebhookEventNormalizerInterface> */
	private array $normalizers = [];

	/**
	 * @param iterable<WebhookSignatureVerifierInterface> $gatewayVerifiers
	 * @param iterable<WebhookEventNormalizerInterface>   $gatewayNormalizers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.webhook_verifier')]
		iterable $gatewayVerifiers,
		private readonly SecretsApi $secretsApi,
		private readonly EntityManagerInterface $entityManager,
		private readonly MessageBusInterface $messageBus,
		#[Autowire(service: 'limiter.ecommerce_payment_webhook')]
		private readonly RateLimiterFactory $ecommercePaymentWebhookLimiter,
		#[AutowireIterator('iikiti.ecommerce.webhook_normalizer')]
		iterable $gatewayNormalizers = [],
	) {
		foreach ($gatewayVerifiers as $verifier) {
			$this->verifiers[$verifier->getGatewayCode()] = $verifier;
		}
		foreach ($gatewayNormalizers as $normalizer) {
			$this->normalizers[$normalizer->getGatewayCode()] = $normalizer;
		}
	}

	#[Route('/api/ecommerce/webhooks/payment/{gatewayCode}', name: 'api_ecommerce_payment_webhook', methods: ['POST'])]
	public function ingest(string $gatewayCode, Request $request): Response
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return $this->json(['error' => 'Site context required.'], 400);
		}

		$limiter = $this->ecommercePaymentWebhookLimiter->create($request->getClientIp() ?? 'unknown');
		if (!$limiter->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$verifier = $this->verifiers[$gatewayCode] ?? null;
		if (null === $verifier) {
			return $this->json(['error' => 'Unsupported payment gateway.'], 400);
		}

		$rawSecret = $this->secretsApi->get($site, sprintf('ecommerce_webhook_secret_%s', $gatewayCode));
		$signingSecrets = [];
		if (is_string($rawSecret) && '' !== $rawSecret) {
			$signingSecrets = [$rawSecret];
		} elseif (is_array($rawSecret)) {
			foreach ($rawSecret as $item) {
				if (is_string($item) && '' !== $item) {
					$signingSecrets[] = $item;
				}
			}
		}

		if ([] === $signingSecrets || !$verifier->verifyRequest($request, $signingSecrets)) {
			return $this->json(['error' => 'Invalid webhook signature.'], 400);
		}

		$normalizer = $this->normalizers[$gatewayCode] ?? null;
		if (null !== $normalizer) {
			$batch = $normalizer->normalize($request);
		} else {
			$payload = json_decode($request->getContent(), true);
			if (!is_array($payload) || !is_string($payload['id'] ?? null) || !is_string($payload['type'] ?? null)) {
				$batch = null;
			} else {
				$batch = new NormalizedWebhookBatch([
					new NormalizedWebhookEvent($payload['id'], $payload['type'], $payload),
				]);
			}
		}

		if (null === $batch || [] === $batch->events) {
			return $this->json(['error' => 'Malformed webhook payload.'], 400);
		}

		$acceptedCount = 0;
		$duplicateCount = 0;
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$receivedAt = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		foreach ($batch->events as $normalized) {
			$insertedId = $conn->fetchOne(
				sprintf(
					'INSERT INTO %s.ecommerce_payment_webhook_events (site_id, gateway_code, external_event_id, event_type, status, received_at) VALUES (:siteId, :gatewayCode, :externalEventId, :eventType, :status, :receivedAt) ON CONFLICT (site_id, gateway_code, external_event_id) DO NOTHING RETURNING id',
					$qSchema,
				),
				[
					'siteId' => $siteId,
					'gatewayCode' => substr(trim($gatewayCode), 0, 64),
					'externalEventId' => substr(trim($normalized->externalEventId), 0, 191),
					'eventType' => substr(trim($normalized->eventType), 0, 128),
					'status' => 'received',
					'receivedAt' => $receivedAt,
				],
			);
			if (false === $insertedId) {
				++$duplicateCount;
				continue;
			}

			$this->messageBus->dispatch(new ProcessPaymentWebhookMessage(
				siteId: $siteId,
				gatewayCode: $gatewayCode,
				externalEventId: $normalized->externalEventId,
			));
			++$acceptedCount;
		}

		if (null !== $batch->ackBody) {
			return new Response($batch->ackBody, $batch->ackStatus, ['Content-Type' => 'text/plain; charset=UTF-8']);
		}

		if (0 === $acceptedCount && $duplicateCount > 0) {
			return $this->json(['status' => 'duplicate'], 202);
		}

		return $this->json(['status' => 'accepted', 'accepted' => $acceptedCount, 'duplicates' => $duplicateCount], $batch->ackStatus);
	}
}
