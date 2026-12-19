<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceBopis\Entity\BopisLocationConfig;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceBopis\Event\PickupCompletedEvent;
use iikiti\Extension\EcommerceBopis\Event\PickupExpiredEvent;
use iikiti\Extension\EcommerceBopis\Event\PickupReadyEvent;
use iikiti\Extension\EcommerceBopis\Message\SendPickupEmailMessage;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceInventory\Entity\StockReservation;
use iikiti\Extension\EcommerceInventory\Service\InventoryReservationService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class PickupLifecycleService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly InventoryReservationService $reservationService,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
		private readonly EventDispatcherInterface $eventDispatcher,
		#[Target('ecommerce_pickup')]
		private readonly WorkflowInterface $pickupWorkflow,
		#[Target('ecommerce_order')]
		private readonly WorkflowInterface $orderWorkflow,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret = '',
	) {
	}

	public function startPreparing(int $siteId, int $pickupId): PickupOrder
	{
		$pickup = $this->requirePickup($siteId, $pickupId);
		if (!$this->pickupWorkflow->can($pickup, 'start_preparing')) {
			throw new \DomainException(sprintf('Pickup #%d cannot transition to preparing from "%s".', $pickupId, $pickup->getState()));
		}

		$this->pickupWorkflow->apply($pickup, 'start_preparing');
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Started preparing BOPIS pickup for order %s', $pickup->getOrderNumber()),
			action: 'ecom_bopis_pickup_preparing',
			objectType: 'ecommerce_bopis_pickups',
			objectId: $pickup->getId(),
			siteId: $siteId,
		);

		return $pickup;
	}

	public function markReady(int $siteId, int $pickupId): PickupOrder
	{
		/** @var PickupOrder $pickup */
		$pickup = $this->entityManager->wrapInTransaction(function () use ($siteId, $pickupId): PickupOrder {
			$locked = $this->entityManager->find(PickupOrder::class, $pickupId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked instanceof PickupOrder || $locked->getSiteId() !== $siteId) {
				throw new \InvalidArgumentException('Pickup order not found.');
			}
			if (!$this->pickupWorkflow->can($locked, 'mark_ready')) {
				throw new \DomainException(sprintf('Pickup #%d cannot be marked ready from "%s".', $pickupId, $locked->getState()));
			}

			$config = $this->entityManager->getRepository(BopisLocationConfig::class)->findOneBy([
				'siteId' => $siteId,
				'businessLocationId' => $locked->getBusinessLocationId(),
			]);
			$holdDays = $config instanceof BopisLocationConfig ? $config->getPickupHoldDays() : 7;

			$now = new \DateTimeImmutable();
			$expiresAt = $now->modify(sprintf('+%d days', $holdDays));
			$locked->setReadyAt($now);
			$locked->setExpiresAt($expiresAt);
			$this->pickupWorkflow->apply($locked, 'mark_ready');
			$this->entityManager->flush();

			// Keep warehouse stock reservation alive through the pickup hold deadline.
			$this->reservationService->extendOwnerExpiry($siteId, 'bopis_pickup', $locked->getOrderId(), $expiresAt);

			return $locked;
		});

		$expiresIso = $pickup->getExpiresAt()?->format(\DateTimeInterface::ATOM) ?? '';
		$this->auditRecorder->record(
			summary: sprintf('Marked BOPIS pickup ready for order %s', $pickup->getOrderNumber()),
			action: 'ecom_bopis_pickup_ready',
			objectType: 'ecommerce_bopis_pickups',
			objectId: $pickup->getId(),
			siteId: $siteId,
		);

		$this->messageBus->dispatch(new SendPickupEmailMessage(
			siteId: $siteId,
			senderKey: 'bopis_pickup_ready',
			recipientEmail: $pickup->getPickupPersonEmail(),
			context: [
				'order_number' => $pickup->getOrderNumber(),
				'expires_at' => $expiresIso,
			],
		));

		$this->eventDispatcher->dispatch(new PickupReadyEvent(
			siteId: $siteId,
			pickupOrderId: (int) $pickup->getId(),
			orderId: $pickup->getOrderId(),
			orderNumber: $pickup->getOrderNumber(),
			businessLocationId: $pickup->getBusinessLocationId(),
			expiresAt: $expiresIso,
		));

		return $pickup;
	}

	public function handover(
		int $siteId,
		int $pickupId,
		?string $pickupCode,
		int $staffUserId,
		bool $staffOverride = false,
		?string $overrideReason = null,
	): PickupOrder {
		/** @var PickupOrder $pickup */
		$pickup = $this->entityManager->wrapInTransaction(function () use (
			$siteId,
			$pickupId,
			$pickupCode,
			$staffUserId,
			$staffOverride,
			$overrideReason,
		): PickupOrder {
			$locked = $this->entityManager->find(PickupOrder::class, $pickupId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked instanceof PickupOrder || $locked->getSiteId() !== $siteId) {
				throw new \InvalidArgumentException('Pickup order not found.');
			}
			if (!$this->pickupWorkflow->can($locked, 'handover')) {
				throw new \DomainException(sprintf('Pickup #%d cannot be handed over from "%s".', $pickupId, $locked->getState()));
			}

			$order = $this->entityManager->find(Order::class, $locked->getOrderId(), LockMode::PESSIMISTIC_WRITE);
			if (!$order instanceof Order || !in_array($order->getState(), [Order::STATE_PAID, Order::STATE_PROCESSING], true)) {
				throw new \DomainException('Order must be paid or processing before pickup handover.');
			}

			if (!$staffOverride) {
				$expectedHash = BopisFulfillmentProvider::hashPickupCode($siteId, $locked->getOrderId(), (string) ($pickupCode ?? ''), $this->appSecret);
				$normalized = BopisFulfillmentProvider::normalizePickupCode((string) ($pickupCode ?? ''));
				if ('' === $normalized || !hash_equals($locked->getPickupCodeHash(), $expectedHash)) {
					$this->auditRecorder->record(
						summary: sprintf('Failed BOPIS pickup code verification for order %s', $locked->getOrderNumber()),
						action: 'ecom_bopis_pickup_preparing',
						objectType: 'ecommerce_bopis_pickups',
						objectId: $locked->getId(),
						details: ['verification_failed' => true],
						siteId: $siteId,
					);
					throw new \DomainException('Invalid pickup verification code.');
				}
			} elseif (null === $overrideReason || '' === trim($overrideReason)) {
				throw new \DomainException('An override reason is required when bypassing the pickup code.');
			}

			/** @var list<StockReservation> $reservations */
			$reservations = $this->entityManager->getRepository(StockReservation::class)->findBy([
				'siteId' => $siteId,
				'ownerType' => 'bopis_pickup',
				'ownerId' => $locked->getOrderId(),
				'status' => StockReservation::STATUS_ACTIVE,
			]);
			foreach ($reservations as $reservation) {
				$this->reservationService->commitReservation($reservation, 'bopis_picked_up', 'bopis_pickup', $locked->getOrderId());
			}

			$locked->setPickedUpAt(new \DateTimeImmutable());
			$locked->setHandedOverByUserId($staffUserId);
			if (null !== $overrideReason && '' !== trim($overrideReason)) {
				$locked->setNotes(trim($overrideReason));
			}
			$this->pickupWorkflow->apply($locked, 'handover');

			if ($this->orderWorkflow->can($order, 'complete_direct')) {
				$this->orderWorkflow->apply($order, 'complete_direct');
			}

			$this->entityManager->flush();

			return $locked;
		});

		$this->auditRecorder->record(
			summary: sprintf('Completed BOPIS handover for order %s', $pickup->getOrderNumber()),
			action: 'ecom_bopis_pickup_completed',
			objectType: 'ecommerce_bopis_pickups',
			objectId: $pickup->getId(),
			details: [
				'staff_override' => $staffOverride,
				'override_reason' => $staffOverride && null !== $overrideReason ? mb_substr(trim($overrideReason), 0, 200) : null,
			],
			siteId: $siteId,
		);

		$this->messageBus->dispatch(new SendPickupEmailMessage(
			siteId: $siteId,
			senderKey: 'bopis_pickup_completed',
			recipientEmail: $pickup->getPickupPersonEmail(),
			context: ['order_number' => $pickup->getOrderNumber()],
		));

		$this->eventDispatcher->dispatch(new PickupCompletedEvent(
			siteId: $siteId,
			pickupOrderId: (int) $pickup->getId(),
			orderId: $pickup->getOrderId(),
			orderNumber: $pickup->getOrderNumber(),
			businessLocationId: $pickup->getBusinessLocationId(),
		));

		return $pickup;
	}

	public function cancel(int $siteId, int $pickupId, string $reason = ''): PickupOrder
	{
		/** @var PickupOrder $pickup */
		$pickup = $this->entityManager->wrapInTransaction(function () use ($siteId, $pickupId, $reason): PickupOrder {
			$locked = $this->entityManager->find(PickupOrder::class, $pickupId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked instanceof PickupOrder || $locked->getSiteId() !== $siteId) {
				throw new \InvalidArgumentException('Pickup order not found.');
			}
			if (!$this->pickupWorkflow->can($locked, 'cancel')) {
				throw new \DomainException(sprintf('Pickup #%d cannot be cancelled from "%s".', $pickupId, $locked->getState()));
			}

			$this->releasePickupReservations($siteId, $locked->getOrderId(), 'bopis_cancelled');
			$this->pickupWorkflow->apply($locked, 'cancel');
			if ('' !== trim($reason)) {
				$locked->setNotes(trim($reason));
			}
			$this->entityManager->flush();

			return $locked;
		});

		$this->auditRecorder->record(
			summary: sprintf('Cancelled BOPIS pickup for order %s', $pickup->getOrderNumber()),
			action: 'ecom_bopis_pickup_cancelled',
			objectType: 'ecommerce_bopis_pickups',
			objectId: $pickup->getId(),
			siteId: $siteId,
		);

		return $pickup;
	}

	public function expireUnclaimed(?\DateTimeImmutable $now = null, int $limit = 100): int
	{
		$now ??= new \DateTimeImmutable();

		/** @var list<PickupOrder> $expired */
		$expired = $this->entityManager->createQueryBuilder()->
			select('p')->
			from(PickupOrder::class, 'p')->
			where('p.state = :state AND p.expiresAt IS NOT NULL AND p.expiresAt <= :now')->
			setParameter('state', PickupOrder::STATE_READY_FOR_PICKUP)->
			setParameter('now', $now)->
			setMaxResults(max(1, min(500, $limit)))->
			getQuery()->
			getResult();

		$count = 0;
		foreach ($expired as $pickup) {
			$pickupId = $pickup->getId();
			if (null === $pickupId) {
				continue;
			}
			$transitioned = null;
			$this->entityManager->wrapInTransaction(function () use ($pickupId, $now, &$transitioned): void {
				$locked = $this->entityManager->find(PickupOrder::class, $pickupId, LockMode::PESSIMISTIC_WRITE);
				if (!$locked instanceof PickupOrder || PickupOrder::STATE_READY_FOR_PICKUP !== $locked->getState()) {
					return;
				}
				if (null === $locked->getExpiresAt() || $locked->getExpiresAt() > $now) {
					return;
				}
				if (!$this->pickupWorkflow->can($locked, 'expire')) {
					return;
				}
				$this->releasePickupReservations($locked->getSiteId(), $locked->getOrderId(), 'reservation_expired');
				$this->pickupWorkflow->apply($locked, 'expire');
				$this->entityManager->flush();
				$transitioned = $locked;
			});

			if (!$transitioned instanceof PickupOrder) {
				continue;
			}

			$this->auditRecorder->record(
				summary: sprintf('Expired unclaimed BOPIS pickup for order %s', $transitioned->getOrderNumber()),
				action: 'ecom_bopis_pickup_expired',
				objectType: 'ecommerce_bopis_pickups',
				objectId: $transitioned->getId(),
				siteId: $transitioned->getSiteId(),
				actorType: 'system',
			);

			$this->messageBus->dispatch(new SendPickupEmailMessage(
				siteId: $transitioned->getSiteId(),
				senderKey: 'bopis_pickup_expired',
				recipientEmail: $transitioned->getPickupPersonEmail(),
				context: ['order_number' => $transitioned->getOrderNumber()],
			));

			$this->eventDispatcher->dispatch(new PickupExpiredEvent(
				siteId: $transitioned->getSiteId(),
				pickupOrderId: (int) $transitioned->getId(),
				orderId: $transitioned->getOrderId(),
				orderNumber: $transitioned->getOrderNumber(),
				businessLocationId: $transitioned->getBusinessLocationId(),
			));
			++$count;
		}

		return $count;
	}

	private function releasePickupReservations(int $siteId, int $orderId, string $reason): void
	{
		/** @var list<StockReservation> $reservations */
		$reservations = $this->entityManager->getRepository(StockReservation::class)->findBy([
			'siteId' => $siteId,
			'ownerType' => 'bopis_pickup',
			'ownerId' => $orderId,
			'status' => StockReservation::STATUS_ACTIVE,
		]);
		foreach ($reservations as $reservation) {
			$this->reservationService->release($reservation, $reason);
		}
	}

	private function requirePickup(int $siteId, int $pickupId): PickupOrder
	{
		$pickup = $this->entityManager->find(PickupOrder::class, $pickupId);
		if (!$pickup instanceof PickupOrder || $pickup->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('Pickup order not found.');
		}

		return $pickup;
	}
}
