<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\Events\Dto\AvailableSlotDto;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\CapacityHold;
use iikiti\Extension\Events\Entity\ResourceAvailabilityRule;
use iikiti\Extension\Events\Entity\ResourceBlackout;

final readonly class ResourceAvailabilityService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * Computes available booking slots for a resource within [$from, $to] (UTC),
	 * accounting for weekly availability windows, blackouts, asymmetric buffers,
	 * notice, max advance days, and unexpired active/committed capacity holds.
	 *
	 * @return list<AvailableSlotDto>
	 */
	public function listAvailableSlots(
		BookableResource $resource,
		\DateTimeImmutable $fromUtc,
		\DateTimeImmutable $toUtc,
		?\DateTimeImmutable $nowUtc = null,
	): array {
		$fn = function () use ($resource, $fromUtc, $toUtc, $nowUtc): array {
			$resourceId = $resource->getId();
			if (null === $resourceId || !$resource->isEnabled()) {
				return [];
			}

			$siteId = (int) $resource->getSiteId();
			$tz = new \DateTimeZone($resource->getTimezone());
			$utc = new \DateTimeZone('UTC');
			$now = ($nowUtc ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc);

			$from = $fromUtc->setTimezone($utc);
			$to = $toUtc->setTimezone($utc);
			if ($to <= $from) {
				return [];
			}
			$maxTo = $from->modify('+90 days');
			if ($to > $maxTo) {
				$to = $maxTo;
			}

			/** @var list<ResourceAvailabilityRule> $rules */
			$rules = $this->entityManager->getRepository(ResourceAvailabilityRule::class)->findBy([
				'siteId' => $siteId,
				'resourceId' => $resourceId,
				'enabled' => true,
			]);
			if ([] === $rules) {
				return [];
			}

			$padBefore = $resource->getBufferBeforeMin();
			$padAfter = $resource->getBufferAfterMin();

			/** @var list<ResourceBlackout> $blackouts */
			$blackouts = $this->entityManager->createQueryBuilder()->
				select('b')->
				from(ResourceBlackout::class, 'b')->
				where('b.siteId = :siteId AND b.resourceId = :resourceId AND b.endAt > :from AND b.startAt < :to')->
				setParameter('siteId', $siteId)->
				setParameter('resourceId', $resourceId)->
				setParameter('from', $from->modify(sprintf('-%d minutes', $padBefore)))->
				setParameter('to', $to->modify(sprintf('+%d minutes', $padAfter)))->
				getQuery()->
				getResult();

			/** @var list<CapacityHold> $holds */
			$holds = $this->entityManager->createQueryBuilder()->
				select('h')->
				from(CapacityHold::class, 'h')->
				where('h.siteId = :siteId AND h.resourceId = :resourceId AND h.holdKind = :kind')->
				andWhere('(h.status = :committed OR (h.status = :active AND h.expiresAt > :now))')->
				andWhere('h.slotEndAt > :from AND h.slotStartAt < :to')->
				setParameter('siteId', $siteId)->
				setParameter('resourceId', $resourceId)->
				setParameter('kind', CapacityHold::KIND_RESOURCE_SLOT)->
				setParameter('committed', CapacityHold::STATUS_COMMITTED)->
				setParameter('active', CapacityHold::STATUS_ACTIVE)->
				setParameter('now', $now)->
				setParameter('from', $from->modify(sprintf('-%d minutes', $padBefore + $padAfter + 60)))->
				setParameter('to', $to->modify(sprintf('+%d minutes', $padBefore + $padAfter + 60)))->
				getQuery()->
				getResult();

			return $this->computeSlotsFromData($resource, $rules, $blackouts, $holds, $from, $to, $now, $tz, $utc);
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.events.slot_availability', $fn, 'events') : $fn();
	}

	/**
	 * Pure calculation method so unit tests can verify slot math without DB.
	 *
	 * @param list<ResourceAvailabilityRule> $rules
	 * @param list<ResourceBlackout>         $blackouts
	 * @param list<CapacityHold>             $holds
	 *
	 * @return list<AvailableSlotDto>
	 */
	public function computeSlotsFromData(
		BookableResource $resource,
		array $rules,
		array $blackouts,
		array $holds,
		\DateTimeImmutable $fromUtc,
		\DateTimeImmutable $toUtc,
		\DateTimeImmutable $nowUtc,
		\DateTimeZone $tz,
		\DateTimeZone $utc,
	): array {
		$rulesByDow = [];
		foreach ($rules as $rule) {
			if ($rule->isEnabled()) {
				$rulesByDow[$rule->getDayOfWeek()][] = $rule;
			}
		}

		// Filter out expired active holds even when passed directly in unit tests.
		$liveHolds = array_values(array_filter(
			$holds,
			static fn (CapacityHold $h): bool => CapacityHold::STATUS_COMMITTED === $h->getStatus() ||
				(CapacityHold::STATUS_ACTIVE === $h->getStatus() && $h->getExpiresAt() > $nowUtc),
		));

		$durationMin = $resource->getSlotDurationMin();
		$bufferBeforeMin = $resource->getBufferBeforeMin();
		$bufferAfterMin = $resource->getBufferAfterMin();
		$capacity = $resource->getCapacity();

		$cursorDay = $fromUtc->setTimezone($tz)->setTime(0, 0, 0);
		$endDay = $toUtc->setTimezone($tz)->setTime(23, 59, 59);
		$slots = [];

		while ($cursorDay <= $endDay) {
			$dow = (int) $cursorDay->format('w');
			foreach ($rulesByDow[$dow] ?? [] as $rule) {
				[$startH, $startM] = array_map('intval', explode(':', $rule->getStartTime()));
				[$endH, $endM] = array_map('intval', explode(':', $rule->getEndTime()));

				$windowStart = $cursorDay->setTime($startH, $startM, 0);
				$windowEnd = $cursorDay->setTime($endH, $endM, 0);
				$minStart = $nowUtc->modify(sprintf('+%d minutes', $rule->getMinNoticeMin()));
				$maxStart = $nowUtc->modify(sprintf('+%d days', $rule->getMaxAdvanceDays()));

				$slotStartLocal = $windowStart;
				while (true) {
					$slotEndLocal = $slotStartLocal->modify(sprintf('+%d minutes', $durationMin));
					if ($slotEndLocal > $windowEnd) {
						break;
					}

					$slotStartUtc = $slotStartLocal->setTimezone($utc);
					$slotEndUtc = $slotEndLocal->setTimezone($utc);

					if ($slotStartUtc >= $fromUtc && $slotStartUtc < $toUtc && $slotStartUtc >= $minStart && $slotStartUtc <= $maxStart) {
						$bufferedStart = $slotStartUtc->modify(sprintf('-%d minutes', $bufferBeforeMin));
						$bufferedEnd = $slotEndUtc->modify(sprintf('+%d minutes', $bufferAfterMin));

						if (!$this->overlapsBlackout($bufferedStart, $bufferedEnd, $blackouts)) {
							$used = $this->overlappingHoldQuantity($slotStartUtc, $slotEndUtc, $bufferBeforeMin, $bufferAfterMin, $liveHolds);
							$remaining = max(0, $capacity - $used);
							if ($remaining > 0) {
								$slots[] = new AvailableSlotDto(
									startAtUtc: $slotStartUtc->format(\DateTimeInterface::ATOM),
									endAtUtc: $slotEndUtc->format(\DateTimeInterface::ATOM),
									startAtLocal: $slotStartLocal->format(\DateTimeInterface::ATOM),
									endAtLocal: $slotEndLocal->format(\DateTimeInterface::ATOM),
									capacity: $capacity,
									remaining: $remaining,
								);
							}
						}
					}

					$slotStartLocal = $slotEndLocal;
				}
			}

			$cursorDay = $cursorDay->modify('+1 day');
		}

		return $slots;
	}

	/**
	 * @param list<ResourceBlackout> $blackouts
	 */
	private function overlapsBlackout(\DateTimeImmutable $start, \DateTimeImmutable $end, array $blackouts): bool
	{
		foreach ($blackouts as $blackout) {
			if ($blackout->getStartAt() < $end && $blackout->getEndAt() > $start) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enforces asymmetric pre/post buffers bidirectionally between candidate
	 * slots and existing holds.
	 *
	 * @param list<CapacityHold> $holds
	 */
	private function overlappingHoldQuantity(
		\DateTimeImmutable $slotStart,
		\DateTimeImmutable $slotEnd,
		int $bufferBeforeMin,
		int $bufferAfterMin,
		array $holds,
	): int {
		$candBufferedStart = $slotStart->modify(sprintf('-%d minutes', $bufferBeforeMin));
		$candBufferedEnd = $slotEnd->modify(sprintf('+%d minutes', $bufferAfterMin));

		$used = 0;
		foreach ($holds as $hold) {
			$hStart = $hold->getSlotStartAt();
			$hEnd = $hold->getSlotEndAt();
			if (null === $hStart || null === $hEnd) {
				continue;
			}
			$holdBufferedStart = $hStart->modify(sprintf('-%d minutes', $bufferBeforeMin));
			$holdBufferedEnd = $hEnd->modify(sprintf('+%d minutes', $bufferAfterMin));

			if (($hStart < $candBufferedEnd && $hEnd > $candBufferedStart) || ($holdBufferedStart < $slotEnd && $holdBufferedEnd > $slotStart)) {
				$used += $hold->getQuantity();
			}
		}

		return $used;
	}
}
