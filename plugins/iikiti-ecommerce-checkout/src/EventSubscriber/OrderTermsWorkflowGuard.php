<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\EventSubscriber;

use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Contract\OrderTermsEligibilityProviderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\GuardEvent;

/**
 * Guards Net-Terms order transitions (`start_processing_on_terms` and `cancel_unpaid_terms`).
 * Fails closed whenever no OrderTermsEligibilityProviderInterface is registered.
 */
final readonly class OrderTermsWorkflowGuard implements EventSubscriberInterface
{
	public function __construct(
		private ?OrderTermsEligibilityProviderInterface $termsEligibilityProvider = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			'workflow.ecommerce_order.guard.start_processing_on_terms' => 'guardStartProcessingOnTerms',
			'workflow.ecommerce_order.guard.cancel_unpaid_terms' => 'guardCancelUnpaidTerms',
		];
	}

	public function guardStartProcessingOnTerms(GuardEvent $event): void
	{
		$order = $event->getSubject();
		if (!$order instanceof Order || null === $order->getId() || null === $this->termsEligibilityProvider) {
			$event->setBlocked(true, 'Net-terms processing is not enabled for this order.');

			return;
		}

		if (!$this->termsEligibilityProvider->hasActiveNetTerms($order->getSiteId(), $order->getId())) {
			$event->setBlocked(true, 'Order does not have active net payment terms.');
		}
	}

	public function guardCancelUnpaidTerms(GuardEvent $event): void
	{
		$order = $event->getSubject();
		if (!$order instanceof Order || null === $order->getId() || null === $this->termsEligibilityProvider) {
			$event->setBlocked(true, 'Unpaid net-terms cancellation is not enabled for this order.');

			return;
		}

		if (!$this->termsEligibilityProvider->canCancelUnpaidTermsOrder($order->getSiteId(), $order->getId())) {
			$event->setBlocked(true, 'Unpaid net-terms order cannot be cancelled in its current state.');
		}
	}
}
