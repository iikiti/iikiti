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
use iikiti\Extension\EcommercePayments\Message\ProcessPaymentWebhookMessage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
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

		$limiter = $this->ecommercePaymentWebhookLimiter->create($siteId.':'.$gatewayCode.':'.($request->getClientIp() ?? 'unknown'));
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

		if ('square' === $gatewayCode && !$request->attributes->has('_square_notification_url')) {
			$configuredUrl = $this->secretsApi->get($site, 'ecommerce_webhook_notification_url_square');
			if (is_string($configuredUrl) && '' !== trim($configuredUrl)) {
				$request->attributes->set('_square_notification_url', trim($configuredUrl));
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
			$summary = self::extractSafeSummary($normalized->payload, $gatewayCode, $normalized->eventType);
			$insertedId = $conn->fetchOne(
				sprintf(
					'INSERT INTO %s.ecommerce_payment_webhook_events (site_id, gateway_code, external_event_id, event_type, status, received_at, summary_json) VALUES (:siteId, :gatewayCode, :externalEventId, :eventType, :status, :receivedAt, :summaryJson) ON CONFLICT (site_id, gateway_code, external_event_id) DO NOTHING RETURNING id',
					$qSchema,
				),
				[
					'siteId' => $siteId,
					'gatewayCode' => substr(trim($gatewayCode), 0, 64),
					'externalEventId' => substr(trim($normalized->externalEventId), 0, 191),
					'eventType' => substr(trim($normalized->eventType), 0, 128),
					'status' => 'received',
					'receivedAt' => $receivedAt,
					'summaryJson' => [] === $summary ? null : json_encode($summary, JSON_THROW_ON_ERROR),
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

	/**
	 * Extracts only allowlisted, non-PCI, bounded scalar fields for downstream listeners.
	 * Intentionally omits paymentMethodTokenRef so token refs are never duplicated into summary_json.
	 *
	 * @param array<string, mixed> $payload
	 *
	 * @return array<string, scalar|null>
	 */
	public static function extractSafeSummary(array $payload, string $gatewayCode = '', string $eventType = ''): array
	{
		$object = is_array($payload['data']['object'] ?? null) ?
			$payload['data']['object'] :
			(is_array($payload['resource'] ?? null) ? $payload['resource'] : $payload);
		$lastError = is_array($object['last_payment_error'] ?? null) ? $object['last_payment_error'] : [];
		$additionalData = is_array($object['additionalData'] ?? null) ? $object['additionalData'] : [];
		$squarePayment = is_array($object['payment'] ?? null) ? $object['payment'] : [];
		$squareCheckout = is_array($object['checkout'] ?? null) ? $object['checkout'] : [];
		$paypalCustomer = is_array($object['customer'] ?? null) ? $object['customer'] : [];
		$paypalStatusDetails = is_array($object['status_details'] ?? null) ? $object['status_details'] : [];
		$normalizedGateway = strtolower(trim($gatewayCode));
		$normalizedEvent = strtolower(trim($eventType));

		$hostedSessionId = null;
		if (is_string($object['id'] ?? null) && str_starts_with($object['id'], 'cs_')) {
			$hostedSessionId = $object['id'];
		} elseif (is_string($object['setup_token_id'] ?? null)) {
			$hostedSessionId = $object['setup_token_id'];
		} elseif ('paypal' === $normalizedGateway && 'vault.approval-token.created' === $normalizedEvent && is_string($object['id'] ?? null)) {
			$hostedSessionId = $object['id'];
		}

		$merchantReference = is_string($object['merchantReference'] ?? null) ? $object['merchantReference'] : null;

		$candidates = [
			'externalSubscriptionId' => $object['subscription'] ??
				$object['billing_agreement_id'] ??
				$object['external_subscription_id'] ??
				$object['externalSubscriptionId'] ??
				null,
			'externalCustomerId' => (is_string($object['customer'] ?? null) ? $object['customer'] : null) ??
				$paypalCustomer['id'] ??
				$additionalData['shopperReference'] ??
				$squarePayment['customer_id'] ??
				null,
			'gatewayReference' => $object['payment_intent'] ??
				$squareCheckout['id'] ??
				$squarePayment['id'] ??
				$object['pspReference'] ??
				$object['id'] ??
				$object['gateway_reference'] ??
				null,
			'status' => $squareCheckout['status'] ?? $object['status'] ?? null,
			'hostedSessionId' => $hostedSessionId,
			'merchantReference' => $merchantReference,
			'mode' => $object['mode'] ?? null,
			'success' => is_bool($object['success'] ?? null) ?
				($object['success'] ? 'true' : 'false') :
				(is_string($object['success'] ?? null) ? $object['success'] : null),
			'failureCode' => $lastError['decline_code'] ??
				$lastError['code'] ??
				$object['failure_code'] ??
				$object['decline_code'] ??
				$paypalStatusDetails['reason'] ??
				$object['reason'] ??
				null,
			'failureMessage' => $lastError['message'] ?? $object['failure_message'] ?? $object['reason'] ?? null,
			'declineType' => $object['decline_type'] ?? $object['declineType'] ?? null,
		];

		$summary = [];
		foreach ($candidates as $key => $value) {
			if (!is_string($value)) {
				continue;
			}
			$clean = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $value));
			if ('' === $clean) {
				continue;
			}
			$maxLen = 'failureMessage' === $key ? 255 : 191;
			$summary[$key] = mb_substr($clean, 0, $maxLen);
		}

		return $summary;
	}
}
