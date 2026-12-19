<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventOccurrence;

final readonly class OccurrenceSyncService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private RecurrenceExpander $expander,
	) {
	}

	/**
	 * Idempotently materializes occurrences for an Event while preserving
	 * per-occurrence overrides (`is_override = true`).
	 *
	 * @return int Number of occurrences synced (inserted or updated)
	 */
	public function syncForEvent(Event $event, ?\DateTimeImmutable $horizonEndUtc = null): int
	{
		$eventId = $event->getId();
		$siteId = $event->getSiteId();
		$startAt = $event->getStartAt();
		$endAt = $event->getEndAt();

		if (null === $eventId || null === $startAt || null === $endAt) {
			return 0;
		}

		$expanded = $this->expander->expand(
			startAtUtc: $startAt,
			endAtUtc: $endAt,
			timezone: $event->getTimezone(),
			rrule: $event->getRrule(),
			exdates: $event->getExdates(),
			horizonEndUtc: $horizonEndUtc,
		);

		/** @var list<EventOccurrence> $existing */
		$existing = $this->entityManager->getRepository(EventOccurrence::class)->findBy([
			'siteId' => $siteId,
			'eventId' => $eventId,
		]);
		$byKey = [];
		foreach ($existing as $occ) {
			$byKey[$occ->getOccurrenceKey()] = $occ;
		}

		$synced = 0;
		$activeKeys = [];
		foreach ($expanded as $item) {
			$key = $item['occurrenceKey'];
			$activeKeys[$key] = true;
			if (isset($byKey[$key])) {
				$occ = $byKey[$key];
				if ($occ->isOverride()) {
					continue;
				}
				$occ->setStartAt($item['startAt']);
				$occ->setEndAt($item['endAt']);
				$occ->setStatus($event->getStatus());
				++$synced;
			} else {
				$occ = new EventOccurrence(
					siteId: (int) $siteId,
					eventId: (int) $eventId,
					occurrenceKey: $key,
					startAt: $item['startAt'],
					endAt: $item['endAt'],
				);
				$occ->setStatus($event->getStatus());
				$this->entityManager->persist($occ);
				++$synced;
			}
		}

		// Prune stale non-override future occurrences that have no bookings.
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		foreach ($existing as $occ) {
			if (isset($activeKeys[$occ->getOccurrenceKey()]) || $occ->isOverride() || $occ->getStartAt() < $now) {
				continue;
			}
			$hasBookings = $this->entityManager->getRepository(\iikiti\Extension\Events\Entity\EventBooking::class)->count([
				'siteId' => (int) $siteId,
				'occurrenceId' => $occ->getId(),
			]);
			if (0 === $hasBookings) {
				$this->entityManager->remove($occ);
			}
		}

		$this->entityManager->flush();

		return $synced;
	}
}
