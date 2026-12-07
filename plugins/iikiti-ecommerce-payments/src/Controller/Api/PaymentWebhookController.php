<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Controller\Api;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\EcommercePayments\Contract\WebhookSignatureVerifierInterface;
use iikiti\Extension\EcommercePayments\EcommercePaymentsBundle;
use iikiti\Extension\EcommercePayments\Entity\PaymentWebhookEvent;
use iikiti\Extension\EcommercePayments\Message\ProcessPaymentWebhookMessage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommercePaymentsBundle::PLUGIN_SLUG)]
final class PaymentWebhookController extends AbstractController
{
	/** @var array<string, WebhookSignatureVerifierInterface> */
	private array $verifiers = [];

	/**
	 * @param iterable<WebhookSignatureVerifierInterface> $gatewayVerifiers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.webhook_verifier')]
		iterable $gatewayVerifiers,
		private readonly SecretsApi $secretsApi,
		private readonly EntityManagerInterface $entityManager,
		private readonly MessageBusInterface $messageBus,
		#[Autowire(service: 'limiter.ecommerce_payment_webhook')]
		private readonly RateLimiterFactory $ecommercePaymentWebhookLimiter,
	) {
		foreach ($gatewayVerifiers as $verifier) {
			$this->verifiers[$verifier->getGatewayCode()] = $verifier;
		}
	}

	#[Route('/api/ecommerce/webhooks/payment/{gatewayCode}', name: 'api_ecommerce_payment_webhook', methods: ['POST'])]
	public function ingest(string $gatewayCode, Request $request): JsonResponse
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

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_string($payload['id'] ?? null) || !is_string($payload['type'] ?? null)) {
			return $this->json(['error' => 'Malformed webhook payload.'], 400);
		}

		$event = new PaymentWebhookEvent($siteId, $gatewayCode, $payload['id'], $payload['type']);
		try {
			$this->entityManager->persist($event);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['status' => 'duplicate'], 202);
		}

		$this->messageBus->dispatch(new ProcessPaymentWebhookMessage(
			siteId: $siteId,
			gatewayCode: $gatewayCode,
			externalEventId: $payload['id'],
		));

		return $this->json(['status' => 'accepted'], 202);
	}
}
