<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\CapacityHold;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventOccurrenceTierStock;
use iikiti\Extension\Events\Entity\EventTicketTier;

/**
 * Advisory-locked capacity engine for event ticket tiers and bookable resource slots.
 *
 * Lock order invariant (prevents deadlocks):
 *   1. evt_cap:<siteId>:<occurrenceId> (when event-level capacity cap is active)
 *   2. evt_tier:<siteId>:<occurrenceId>:<tierId>
 *   3. evt_res:<siteId>:<resourceId>:<YYYY-MM-DD> (sorted ascending, padded by buffers)
 */
final readonly class CapacityHoldService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ResourceAvailabilityService $availabilityService,
		private AuditRecorder $auditRecorder,
		private ?DatabaseTableNameResolver $tableNames = null,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	public function holdTickets(
		int $siteId,
		int $occurrenceId,
		int $tierId,
		int $quantity,
		string $ownerTokenHash,
		int $ttlSeconds = 900,
		bool $requirePublished = true,
	): CapacityHold {
		if ($quantity <= 0) {
			throw new \InvalidArgumentException('Hold quantity must be positive.');
		}

		$fn = function () use ($siteId, $occurrenceId, $tierId, $quantity, $ownerTokenHash, $ttlSeconds, $requirePublished): CapacityHold {
			$expiresAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->
				modify(sprintf('+%d seconds', max(60, min(86400, $ttlSeconds))));

			$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $occurrenceId, $tierId, $quantity, $ownerTokenHash, $expiresAt, $requirePublished): CapacityHold|string {
				$occ = $this->entityManager->find(EventOccurrence::class, $occurrenceId);
				if (null === $occ || $occ->getSiteId() !== $siteId) {
					return 'Event occurrence not found.';
				}
				if (EventOccurrence::STATUS_CANCELLED === $occ->getStatus()) {
					return 'Cannot hold tickets for a cancelled occurrence.';
				}

				$tier = $this->entityManager->find(EventTicketTier::class, $tierId);
				if (null === $tier || $tier->getSiteId() !== $siteId || $tier->getEventId() !== $occ->getEventId()) {
					return 'Ticket tier not found for this event.';
				}
				$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
				if (!$tier->isOnSaleAt($now)) {
					return 'Ticket tier is not currently on sale.';
				}
				if ($quantity < $tier->getMinPerOrder() || $quantity > $tier->getMaxPerOrder()) {
					return sprintf('Quantity must be between %d and %d.', $tier->getMinPerOrder(), $tier->getMaxPerOrder());
				}

				$event = $this->entityManager->find(Event::class, $occ->getEventId());
				if (null === $event || (int) $event->getSiteId() !== $siteId) {
					return 'Event not found.';
				}
				if ($requirePublished && true !== $event->isPublished()) {
					return 'Cannot hold tickets for an unpublished event.';
				}

				$eventCap = $occ->getCapacityOverride() ?? $event->getCapacityTotal();

				// Deterministic lock order: evt_cap first, then evt_tier.
				if (null !== $eventCap) {
					$this->acquireLock(sprintf('evt_cap:%d:%d', $siteId, $occurrenceId));
					$stockTable = $this->resolveTable('events_occurrence_tier_stock');
					$usedAcrossTiers = (int) $this->entityManager->getConnection()->fetchOne(
						sprintf('SELECT COALESCE(SUM(reserved_count + sold_count), 0) FROM %s WHERE site_id = :siteId AND occurrence_id = :occId', $stockTable),
						['siteId' => $siteId, 'occId' => $occurrenceId],
					);
					if (($usedAcrossTiers + $quantity) > $eventCap) {
						return 'Insufficient remaining event capacity.';
					}
				}

				$this->acquireLock(sprintf('evt_tier:%d:%d:%d', $siteId, $occurrenceId, $tierId));

				$stock = $this->lockTierStock($siteId, $occurrenceId, $tierId);
				if (null === $stock) {
					$stock = new EventOccurrenceTierStock($siteId, $occurrenceId, $tierId, $tier->getCapacity());
					$this->entityManager->persist($stock);
					$this->entityManager->flush();
				}

				if (!$stock->canReserve($quantity)) {
					return 'Insufficient ticket capacity for this tier.';
				}
				$stock->reserve($quantity);

				$hold = new CapacityHold(
					siteId: $siteId,
					holdKind: CapacityHold::KIND_TICKET_TIER,
					quantity: $quantity,
					ownerTokenHash: $ownerTokenHash,
					expiresAt: $expiresAt,
					occurrenceId: $occurrenceId,
					tierId: $tierId,
				);
				$this->entityManager->persist($hold);
				$this->entityManager->flush();

				return $hold;
			});

			// Throw outside wrapInTransaction() so Doctrine does not close the EntityManager.
			if (is_string($result)) {
				throw new \DomainException($result);
			}

			return $result;
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.events.hold_acquire', $fn, 'events') : $fn();
	}

	public function holdResourceSlot(
		int $siteId,
		int $resourceId,
		\DateTimeImmutable $slotStartUtc,
		\DateTimeImmutable $slotEndUtc,
		int $quantity,
		string $ownerTokenHash,
		int $ttlSeconds = 900,
	): CapacityHold {
		if ($quantity <= 0) {
			throw new \InvalidArgumentException('Hold quantity must be positive.');
		}

		$fn = function () use ($siteId, $resourceId, $slotStartUtc, $slotEndUtc, $quantity, $ownerTokenHash, $ttlSeconds): CapacityHold {
			$utc = new \DateTimeZone('UTC');
			$start = $slotStartUtc->setTimezone($utc);
			$end = $slotEndUtc->setTimezone($utc);
			$expiresAt = new \DateTimeImmutable('now', $utc)->
				modify(sprintf('+%d seconds', max(60, min(86400, $ttlSeconds))));

			$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $resourceId, $start, $end, $quantity, $ownerTokenHash, $expiresAt): CapacityHold|string {
				$resource = $this->entityManager->find(BookableResource::class, $resourceId);
				if (null === $resource || (int) $resource->getSiteId() !== $siteId || !$resource->isEnabled()) {
					return 'Bookable resource not found or disabled.';
				}

				$bufferedStart = $start->modify(sprintf('-%d minutes', $resource->getBufferBeforeMin()));
				$bufferedEnd = $end->modify(sprintf('+%d minutes', $resource->getBufferAfterMin()));
				$dayKeys = array_values(array_unique([
					$bufferedStart->format('Y-m-d'),
					$start->format('Y-m-d'),
					$end->format('Y-m-d'),
					$bufferedEnd->format('Y-m-d'),
				]));
				sort($dayKeys);
				foreach ($dayKeys as $dayKey) {
					$this->acquireLock(sprintf('evt_res:%d:%d:%s', $siteId, $resourceId, $dayKey));
				}

				$available = $this->availabilityService->listAvailableSlots(
					$resource,
					$start->modify('-1 minute'),
					$end->modify('+1 minute'),
				);
				$matched = null;
				foreach ($available as $slot) {
					if ($slot->startAtUtc === $start->format(\DateTimeInterface::ATOM) && $slot->endAtUtc === $end->format(\DateTimeInterface::ATOM)) {
						$matched = $slot;
						break;
					}
				}
				if (null === $matched || $matched->remaining < $quantity) {
					return 'Selected time slot is no longer available.';
				}

				$hold = new CapacityHold(
					siteId: $siteId,
					holdKind: CapacityHold::KIND_RESOURCE_SLOT,
					quantity: $quantity,
					ownerTokenHash: $ownerTokenHash,
					expiresAt: $expiresAt,
					resourceId: $resourceId,
					slotStartAt: $start,
					slotEndAt: $end,
				);
				$this->entityManager->persist($hold);
				$this->entityManager->flush();

				return $hold;
			});

			if (is_string($result)) {
				throw new \DomainException($result);
			}

			return $result;
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.events.hold_acquire', $fn, 'events') : $fn();
	}

	/**
	 * Validates an existing unattached active hold for consumption by POST /bookings.
	 */
	public function validateActiveHoldForBooking(
		int $siteId,
		int $holdId,
		string $rawOwnerToken,
		string $expectedKind,
		?int $occurrenceId = null,
		?int $tierId = null,
		?int $resourceId = null,
		?int $quantity = null,
	): CapacityHold {
		$hold = $this->entityManager->find(CapacityHold::class, $holdId);
		if (null === $hold || $hold->getSiteId() !== $siteId || $hold->getHoldKind() !== $expectedKind) {
			throw new \DomainException('Capacity hold not found.');
		}
		if ('' === trim($rawOwnerToken) || !hash_equals($hold->getOwnerTokenHash(), hash('sha256', trim($rawOwnerToken)))) {
			throw new \DomainException('Invalid hold owner token.');
		}
		if (CapacityHold::STATUS_ACTIVE !== $hold->getStatus() || null !== $hold->getBookingId()) {
			throw new \DomainException('Capacity hold is no longer active.');
		}
		if ($hold->getExpiresAt() <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
			throw new \DomainException('Capacity hold has expired.');
		}
		if (null !== $occurrenceId && $hold->getOccurrenceId() !== $occurrenceId) {
			throw new \DomainException('Hold occurrence does not match booking.');
		}
		if (null !== $tierId && $hold->getTierId() !== $tierId) {
			throw new \DomainException('Hold tier does not match booking.');
		}
		if (null !== $resourceId && $hold->getResourceId() !== $resourceId) {
			throw new \DomainException('Hold resource does not match booking.');
		}
		if (null !== $quantity && $hold->getQuantity() !== $quantity) {
			throw new \DomainException('Hold quantity does not match booking.');
		}

		return $hold;
	}

	public function commitHold(CapacityHold $hold, EventBooking $booking): void
	{
		$holdId = $hold->getId();
		if (null === $holdId) {
			return;
		}

		$this->entityManager->wrapInTransaction(function () use ($holdId, $hold, $booking): void {
			$siteId = $hold->getSiteId();
			$this->acquireLockForHold($hold);

			/** @var CapacityHold|null $locked */
			$locked = $this->entityManager->find(CapacityHold::class, $holdId, LockMode::PESSIMISTIC_WRITE);
			if (null === $locked || CapacityHold::STATUS_ACTIVE !== $locked->getStatus()) {
				return;
			}

			$locked->setStatus(CapacityHold::STATUS_COMMITTED);
			$locked->setBookingId($booking->getId());

			if (CapacityHold::KIND_TICKET_TIER === $locked->getHoldKind() && null !== $locked->getOccurrenceId() && null !== $locked->getTierId()) {
				$stock = $this->lockTierStock($siteId, $locked->getOccurrenceId(), $locked->getTierId());
				$stock?->commitFromReserved($locked->getQuantity());
			}

			$this->entityManager->flush();
		});
	}

	/**
	 * @param list<string> $allowedFromStatuses
	 */
	public function releaseHold(
		CapacityHold $hold,
		string $targetStatus = CapacityHold::STATUS_RELEASED,
		array $allowedFromStatuses = [CapacityHold::STATUS_ACTIVE, CapacityHold::STATUS_COMMITTED],
		?\DateTimeImmutable $requireExpiredBefore = null,
		bool $expireLinkedBooking = false,
	): bool {
		$holdId = $hold->getId();
		if (null === $holdId) {
			return false;
		}

		/** @var bool $released */
		$released = $this->entityManager->wrapInTransaction(function () use ($holdId, $hold, $targetStatus, $allowedFromStatuses, $requireExpiredBefore, $expireLinkedBooking): bool {
			$siteId = $hold->getSiteId();
			$this->acquireLockForHold($hold);

			/** @var CapacityHold|null $locked */
			$locked = $this->entityManager->find(CapacityHold::class, $holdId, LockMode::PESSIMISTIC_WRITE);
			if (null === $locked) {
				return false;
			}
			$prevStatus = $locked->getStatus();
			if (!in_array($prevStatus, $allowedFromStatuses, true)) {
				return false;
			}
			if (null !== $requireExpiredBefore && $locked->getExpiresAt() > $requireExpiredBefore) {
				return false;
			}

			$locked->setStatus($targetStatus);

			if (CapacityHold::KIND_TICKET_TIER === $locked->getHoldKind() && null !== $locked->getOccurrenceId() && null !== $locked->getTierId()) {
				$stock = $this->lockTierStock($siteId, $locked->getOccurrenceId(), $locked->getTierId());
				if (null !== $stock) {
					if (CapacityHold::STATUS_ACTIVE === $prevStatus) {
						$stock->releaseReserved($locked->getQuantity());
					} else {
						$stock->releaseSold($locked->getQuantity());
					}
				}
			}

			if ($expireLinkedBooking && null !== $locked->getBookingId()) {
				/** @var EventBooking|null $booking */
				$booking = $this->entityManager->find(EventBooking::class, $locked->getBookingId(), LockMode::PESSIMISTIC_WRITE);
				if (null !== $booking && $booking->getSiteId() === $siteId && in_array($booking->getState(), [EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT], true)) {
					$booking->setState(EventBooking::STATE_EXPIRED);
				}
			}

			$this->entityManager->flush();

			return true;
		});

		return $released;
	}

	public function releaseExpired(?\DateTimeImmutable $now = null, int $limit = 200): int
	{
		$cutoff = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$boundedLimit = max(1, min(500, $limit));

		/** @var list<CapacityHold> $expired */
		$expired = $this->entityManager->createQueryBuilder()->
			select('h')->
			from(CapacityHold::class, 'h')->
			where('h.status = :active AND h.expiresAt <= :cutoff')->
			setParameter('active', CapacityHold::STATUS_ACTIVE)->
			setParameter('cutoff', $cutoff)->
			orderBy('h.expiresAt', 'ASC')->
			setMaxResults($boundedLimit)->
			getQuery()->
			getResult();

		$count = 0;
		foreach ($expired as $hold) {
			// Restrict to STATUS_ACTIVE + re-check expiry under lock so committed (paid) holds are never expired.
			$didExpire = $this->releaseHold(
				hold: $hold,
				targetStatus: CapacityHold::STATUS_EXPIRED,
				allowedFromStatuses: [CapacityHold::STATUS_ACTIVE],
				requireExpiredBefore: $cutoff,
				expireLinkedBooking: true,
			);
			if ($didExpire) {
				++$count;
			}
		}

		if ($count > 0) {
			$this->auditRecorder->record(
				summary: sprintf('Released %d expired event/resource capacity holds.', $count),
				action: 'events_hold_expired_batch',
				objectType: 'events_capacity_holds',
				details: ['count' => $count],
				actorType: 'system',
			);
		}

		return $count;
	}

	/**
	 * Returns remaining capacity info for a single (occurrence, tier) pair,
	 * respecting any occurrence/event-level total capacity cap.
	 *
	 * @return array{capacity: int|null, reserved: int, sold: int, remaining: int|null}
	 */
	public function getTierAvailability(EventOccurrence $occ, EventTicketTier $tier, ?EventOccurrenceTierStock $stock = null): array
	{
		if (null === $stock) {
			/** @var EventOccurrenceTierStock|null $stock */
			$stock = $this->entityManager->getRepository(EventOccurrenceTierStock::class)->findOneBy([
				'siteId' => $occ->getSiteId(),
				'occurrenceId' => $occ->getId(),
				'tierId' => $tier->getId(),
			]);
		}

		$cap = null !== $stock ? $stock->getCapacity() : $tier->getCapacity();
		$reserved = null !== $stock ? $stock->getReservedCount() : 0;
		$sold = null !== $stock ? $stock->getSoldCount() : 0;
		$remaining = null !== $cap ? max(0, $cap - $reserved - $sold) : null;

		$event = $this->entityManager->find(Event::class, $occ->getEventId());
		if (null !== $event && (int) $event->getSiteId() === $occ->getSiteId()) {
			$eventCap = $occ->getCapacityOverride() ?? $event->getCapacityTotal();
			if (null !== $eventCap) {
				$stockTable = $this->resolveTable('events_occurrence_tier_stock');
				$usedAcross = (int) $this->entityManager->getConnection()->fetchOne(
					sprintf('SELECT COALESCE(SUM(reserved_count + sold_count), 0) FROM %s WHERE site_id = :siteId AND occurrence_id = :occId', $stockTable),
					['siteId' => $occ->getSiteId(), 'occId' => $occ->getId()],
				);
				$eventRemaining = max(0, $eventCap - $usedAcross);
				$remaining = null === $remaining ? $eventRemaining : min($remaining, $eventRemaining);
			}
		}

		return [
			'capacity' => $cap,
			'reserved' => $reserved,
			'sold' => $sold,
			'remaining' => $remaining,
		];
	}

	private function acquireLockForHold(CapacityHold $hold): void
	{
		$siteId = $hold->getSiteId();
		if (CapacityHold::KIND_TICKET_TIER === $hold->getHoldKind() && null !== $hold->getOccurrenceId() && null !== $hold->getTierId()) {
			$occ = $this->entityManager->find(EventOccurrence::class, $hold->getOccurrenceId());
			if (null !== $occ && $occ->getSiteId() === $siteId) {
				$event = $this->entityManager->find(Event::class, $occ->getEventId());
				$eventCap = null !== $event && (int) $event->getSiteId() === $siteId ?
					($occ->getCapacityOverride() ?? $event->getCapacityTotal()) :
					$occ->getCapacityOverride();
				if (null !== $eventCap) {
					$this->acquireLock(sprintf('evt_cap:%d:%d', $siteId, $hold->getOccurrenceId()));
				}
			}
			$this->acquireLock(sprintf('evt_tier:%d:%d:%d', $siteId, $hold->getOccurrenceId(), $hold->getTierId()));

			return;
		}

		if (CapacityHold::KIND_RESOURCE_SLOT === $hold->getHoldKind() && null !== $hold->getResourceId() && null !== $hold->getSlotStartAt() && null !== $hold->getSlotEndAt()) {
			$resource = $this->entityManager->find(BookableResource::class, $hold->getResourceId());
			$before = null !== $resource && (int) $resource->getSiteId() === $siteId ? $resource->getBufferBeforeMin() : 0;
			$after = null !== $resource && (int) $resource->getSiteId() === $siteId ? $resource->getBufferAfterMin() : 0;
			$dayKeys = array_values(array_unique([
				$hold->getSlotStartAt()->modify(sprintf('-%d minutes', $before))->format('Y-m-d'),
				$hold->getSlotStartAt()->format('Y-m-d'),
				$hold->getSlotEndAt()->format('Y-m-d'),
				$hold->getSlotEndAt()->modify(sprintf('+%d minutes', $after))->format('Y-m-d'),
			]));
			sort($dayKeys);
			foreach ($dayKeys as $dayKey) {
				$this->acquireLock(sprintf('evt_res:%d:%d:%s', $siteId, $hold->getResourceId(), $dayKey));
			}
		}
	}

	private function lockTierStock(int $siteId, int $occurrenceId, int $tierId): ?EventOccurrenceTierStock
	{
		/** @var EventOccurrenceTierStock|null $stock */
		$stock = $this->entityManager->createQueryBuilder()->
			select('s')->
			from(EventOccurrenceTierStock::class, 's')->
			where('s.siteId = :siteId AND s.occurrenceId = :occId AND s.tierId = :tierId')->
			setParameter('siteId', $siteId)->
			setParameter('occId', $occurrenceId)->
			setParameter('tierId', $tierId)->
			getQuery()->
			setLockMode(LockMode::PESSIMISTIC_WRITE)->
			getOneOrNullResult();

		return $stock;
	}

	private function acquireLock(string $lockKey): void
	{
		$this->entityManager->getConnection()->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => $lockKey],
		);
	}

	private function resolveTable(string $baseName): string
	{
		return null !== $this->tableNames ? $this->tableNames->resolve($baseName) : $baseName;
	}
}
