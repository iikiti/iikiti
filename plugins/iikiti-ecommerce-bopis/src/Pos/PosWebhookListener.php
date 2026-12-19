<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pos;

use iikiti\Extension\EcommercePayments\Event\PaymentWebhookReceivedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Finalizes async Stripe Terminal & Square Terminal POS checkouts when webhooks arrive.
 */
final readonly class PosWebhookListener implements EventSubscriberInterface
{
	public function __construct(
		private PosCheckoutService $posCheckoutService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			PaymentWebhookReceivedEvent::class => 'onWebhookReceived',
		];
	}

	public function onWebhookReceived(PaymentWebhookReceivedEvent $event): void
	{
		$gateway = strtolower($event->gatewayCode);
		$type = strtolower($event->eventType);
		$extRef = isset($event->summary['gatewayReference']) && is_string($event->summary['gatewayReference']) ?
			$event->summary['gatewayReference'] :
			null;
		if (null === $extRef || '' === $extRef) {
			return;
		}

		if ('stripe' === $gateway) {
			match ($type) {
				'payment_intent.succeeded' => $this->posCheckoutService->finalizeByExternalReference($event->siteId, $extRef, 'succeeded'),
				'payment_intent.payment_failed', 'terminal.reader.action_failed' => $this->posCheckoutService->finalizeByExternalReference(
					$event->siteId,
					$extRef,
					'failed',
					isset($event->summary['failureMessage']) && is_string($event->summary['failureMessage']) ? $event->summary['failureMessage'] : null,
				),
				'payment_intent.canceled' => $this->posCheckoutService->finalizeByExternalReference($event->siteId, $extRef, 'cancelled'),
				default => null,
			};

			return;
		}

		if ('square' === $gateway && 'terminal.checkout.updated' === $type) {
			$status = strtoupper((string) ($event->summary['status'] ?? ''));
			match ($status) {
				'COMPLETED' => $this->posCheckoutService->finalizeByExternalReference($event->siteId, $extRef, 'succeeded'),
				'FAILED' => $this->posCheckoutService->finalizeByExternalReference($event->siteId, $extRef, 'failed'),
				'CANCELED' => $this->posCheckoutService->finalizeByExternalReference($event->siteId, $extRef, 'cancelled'),
				default => null,
			};
		}
	}
}
