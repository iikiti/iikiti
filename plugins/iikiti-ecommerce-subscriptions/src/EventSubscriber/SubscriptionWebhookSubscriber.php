<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommercePayments\Event\PaymentWebhookReceivedEvent;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateTokenService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reacts to verified, deduplicated payment webhook events scoped by (site_id, gateway_code, external_subscription_id)
 * and unambiguous card-update session completion events bound by (site_id, hosted_session_id).
 */
final readonly class SubscriptionWebhookSubscriber implements EventSubscriberInterface
{
	private const array FAILURE_EVENTS = [
		'invoice.payment_failed',
		'charge.failed',
		'payment_intent.payment_failed',
		'subscription.payment_failed',
	];

	private const array RECOVERY_EVENTS = [
		'invoice.paid',
		'invoice.payment_succeeded',
		'subscription.payment_succeeded',
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private SubscriptionDunningService $dunningService,
		private ?PaymentGatewayRegistry $gatewayRegistry = null,
		private ?SubscriptionCardUpdateTokenService $tokenService = null,
		private ?SubscriptionCardUpdateService $cardUpdateService = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			PaymentWebhookReceivedEvent::class => 'onWebhookReceived',
		];
	}

	public function onWebhookReceived(PaymentWebhookReceivedEvent $event): void
	{
		$eventType = strtolower(trim($event->eventType));

		if ($this->isCardUpdateCompletionEvent($event->gatewayCode, $eventType, $event->summary)) {
			$this->handleCardUpdateCompletion($event);

			return;
		}

		$isFailure = in_array($eventType, self::FAILURE_EVENTS, true);
		$isRecovery = in_array($eventType, self::RECOVERY_EVENTS, true);
		if (!$isFailure && !$isRecovery) {
			return;
		}

		$externalSubId = is_string($event->summary['externalSubscriptionId'] ?? null) ?
			trim($event->summary['externalSubscriptionId']) :
			'';
		if ('' === $externalSubId) {
			return;
		}

		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'siteId' => $event->siteId,
			'gatewayCode' => $event->gatewayCode,
			'externalSubscriptionId' => $externalSubId,
		]);
		if (!$sub instanceof Subscription || null === $sub->getId()) {
			return;
		}

		$gatewayRef = is_string($event->summary['gatewayReference'] ?? null) ? $event->summary['gatewayReference'] : null;

		if ($isRecovery) {
			$isRecoverable = Subscription::STATE_PAST_DUE === $sub->getState() ||
				(Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus());
			if ($isRecoverable) {
				$this->dunningService->recoverSubscription($event->siteId, $sub->getId(), $gatewayRef);
			}

			return;
		}

		$this->dunningService->initiateOrRecordFailure(
			siteId: $event->siteId,
			subscriptionId: $sub->getId(),
			cycleId: $sub->getActiveCycleId(),
			source: SubscriptionDunningAttempt::SOURCE_WEBHOOK,
			idempotencyKey: sprintf('wh:%s:%s', $event->gatewayCode, $event->externalEventId),
			declineType: is_string($event->summary['declineType'] ?? null) ? $event->summary['declineType'] : null,
			declineCode: is_string($event->summary['failureCode'] ?? null) ? $event->summary['failureCode'] : null,
			message: is_string($event->summary['failureMessage'] ?? null) ? $event->summary['failureMessage'] : 'Payment failed via gateway webhook.',
			gatewayRef: $gatewayRef,
		);
	}

	/**
	 * @param array<string, scalar|null> $summary
	 */
	private function isCardUpdateCompletionEvent(string $gatewayCode, string $eventType, array $summary): bool
	{
		return match ($gatewayCode) {
			'stripe' => 'checkout.session.completed' === $eventType && 'setup' === ($summary['mode'] ?? null),
			'paypal' => 'vault.approval-token.created' === $eventType,
			'adyen' => 'authorisation' === $eventType && 'true' === strtolower((string) ($summary['success'] ?? '')),
			default => false,
		};
	}

	private function handleCardUpdateCompletion(PaymentWebhookReceivedEvent $event): void
	{
		if (null === $this->gatewayRegistry || null === $this->tokenService || null === $this->cardUpdateService) {
			return;
		}

		$merchantReference = is_string($event->summary['merchantReference'] ?? null) ?
			trim($event->summary['merchantReference']) :
			'';
		$hostedSessionId = is_string($event->summary['hostedSessionId'] ?? null) ?
			trim($event->summary['hostedSessionId']) :
			'';

		$boundToken = null;
		if ('adyen' === $event->gatewayCode && '' !== $merchantReference) {
			$boundToken = $this->tokenService->findUsableBySiteAndMerchantReference($event->siteId, $merchantReference);
		}
		if (null === $boundToken && '' !== $hostedSessionId) {
			$boundToken = $this->tokenService->findUsableBySiteAndHostedSession($event->siteId, $hostedSessionId);
		}
		if (null === $boundToken || null === $boundToken->getId()) {
			return;
		}

		$sessionId = '' !== $hostedSessionId ? $hostedSessionId : trim($boundToken->getHostedSessionId() ?? '');
		if ('' === $sessionId) {
			return;
		}

		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'id' => $boundToken->getSubscriptionId(),
			'siteId' => $event->siteId,
			'gatewayCode' => $event->gatewayCode,
		]);
		if (!$sub instanceof Subscription || null === $sub->getId()) {
			return;
		}

		$updater = $this->gatewayRegistry->getUpdater($event->gatewayCode);
		if (null === $updater || !$updater->supportsHostedUpdateSession()) {
			return;
		}

		// Always verify server-side with the gateway (never trust webhook summary alone).
		$confirm = $updater->confirmUpdateSession(
			$event->siteId,
			$sub->getUserId(),
			$sessionId,
			$sub->getExternalCustomerId(),
		);
		if ('updated' !== $confirm['status'] || !is_string($confirm['paymentMethodTokenRef']) || '' === trim($confirm['paymentMethodTokenRef'])) {
			return;
		}

		$this->cardUpdateService->applyVerifiedCardUpdate(
			$event->siteId,
			$sub->getId(),
			$boundToken->getId(),
			trim($confirm['paymentMethodTokenRef']),
			$confirm['externalCustomerId'] ?? $sub->getExternalCustomerId(),
			'system',
		);
	}
}
