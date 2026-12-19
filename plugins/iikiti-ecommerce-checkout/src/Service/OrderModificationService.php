<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderModificationGuardInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class OrderModificationService
{
	/** @var list<CheckoutTenderInterface> */
	private array $checkoutTenders = [];

	/** @var list<OrderModificationGuardInterface> */
	private array $modificationGuards = [];

	/**
	 * @param iterable<CheckoutTenderInterface>         $checkoutTenders
	 * @param iterable<OrderModificationGuardInterface> $modificationGuards
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly OrderModificationPolicy $policy,
		#[Target('ecommerce_order')]
		private readonly WorkflowInterface $orderWorkflow,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly AuditRecorder $auditRecorder,
		#[AutowireIterator('iikiti.ecommerce.checkout_tender')]
		iterable $checkoutTenders = [],
		#[AutowireIterator('iikiti.ecommerce.order_modification_guard')]
		iterable $modificationGuards = [],
	) {
		foreach ($checkoutTenders as $tender) {
			$this->checkoutTenders[] = $tender;
		}
		foreach ($modificationGuards as $guard) {
			$this->modificationGuards[] = $guard;
		}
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
			$conn = $this->entityManager->getConnection();
			$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
			$hasPackedOrShipped = (int) $conn->fetchOne(
				sprintf("SELECT COUNT(*) FROM %s.ecommerce_shipments WHERE site_id = :siteId AND order_id = :orderId AND state IN ('packed', 'shipped', 'in_transit', 'delivered')", $qSchema),
				['siteId' => $locked->getSiteId(), 'orderId' => $orderId],
			) > 0;
			$digitalCount = (int) $conn->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s.ecommerce_digital_entitlements WHERE order_id = :orderId', $qSchema),
				['orderId' => $orderId],
			);
			$downloadedCount = (int) $conn->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s.ecommerce_digital_entitlements WHERE order_id = :orderId AND download_count > 0', $qSchema),
				['orderId' => $orderId],
			);

			if (!$this->policy->canModify($locked, $settings, OrderModificationPolicy::ACTION_CANCEL, $hasPackedOrShipped, $digitalCount > 0, $hasDownloadedDigitalItem || $downloadedCount > 0)) {
				throw new \DomainException('Order cannot be self-cancelled.');
			}
			foreach ($this->modificationGuards as $guard) {
				$denial = $guard->canModify($locked->getSiteId(), $orderId, OrderModificationPolicy::ACTION_CANCEL);
				if (null !== $denial) {
					throw new \DomainException(sprintf('Order cannot be self-cancelled (%s).', $denial));
				}
			}
			if (!$this->orderWorkflow->can($locked, 'cancel')) {
				throw new \DomainException('Order state does not allow cancellation.');
			}
			$this->orderWorkflow->apply($locked, 'cancel');

			// Reverse any applied non-gateway tenders (gift cards / store credit) atomically on cancellation.
			foreach ($this->checkoutTenders as $tender) {
				$tender->refundInTransaction(
					siteId: $locked->getSiteId(),
					orderId: $orderId,
					amount: $locked->getTotal(),
					idempotencyKey: sprintf('cancel:%d:%s', $orderId, $tender->getCode()),
				);
			}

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
