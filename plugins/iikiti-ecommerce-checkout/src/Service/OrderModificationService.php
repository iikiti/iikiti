<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class OrderModificationService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly OrderModificationPolicy $policy,
		#[Target('ecommerce_order')]
		private readonly WorkflowInterface $orderWorkflow,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	public function selfCancel(int $orderId, StoreSettings $settings, bool $hasDownloadedDigitalItem = false): Order
	{
		/** @var Order $order */
		$order = $this->entityManager->wrapInTransaction(function () use ($orderId, $settings, $hasDownloadedDigitalItem): Order {
			/** @var Order|null $locked */
			$locked = $this->entityManager->find(Order::class, $orderId, LockMode::PESSIMISTIC_WRITE);
			if (null === $locked) {
				throw new \InvalidArgumentException('Order not found.');
			}
			if (!$this->policy->canModify($locked, $settings, OrderModificationPolicy::ACTION_CANCEL, false, $hasDownloadedDigitalItem, $hasDownloadedDigitalItem)) {
				throw new \DomainException('Order cannot be self-cancelled.');
			}
			if (!$this->orderWorkflow->can($locked, 'cancel')) {
				throw new \DomainException('Order state does not allow cancellation.');
			}
			$this->orderWorkflow->apply($locked, 'cancel');
			$this->entityManager->flush();

			return $locked;
		});

		$this->auditRecorder->record(
			summary: sprintf('Customer self-cancelled order %s', $order->getOrderNumber()),
			action: 'ecom_order_cancelled',
			objectType: 'ecommerce_orders',
			objectId: $order->getId(),
			siteId: $order->getSiteId(),
		);

		$this->eventDispatcher->dispatch(new OrderModifiedEvent(
			siteId: $order->getSiteId(),
			orderId: (int) $order->getId(),
			orderNumber: $order->getOrderNumber(),
			modificationType: 'self_cancel',
		));

		return $order;
	}
}
