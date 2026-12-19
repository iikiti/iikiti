<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Unit;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\CapacityHold;
use iikiti\Extension\Events\Entity\ResourceAvailabilityRule;
use iikiti\Extension\Events\Entity\ResourceBlackout;
use iikiti\Extension\Events\Service\ResourceAvailabilityService;
use PHPUnit\Framework\TestCase;

final class ResourceAvailabilityServiceTest extends TestCase
{
	public function testComputesSlotsRespectingBlackoutsBuffersAndHolds(): void
	{
		$service = new ResourceAvailabilityService($this->createStub(EntityManagerInterface::class));
		$utc = new \DateTimeZone('UTC');

		$resource = new BookableResource();
		$resource->setSiteId(1);
		$resource->setSlug('studio-a');
		$resource->setSlotDurationMin(60);
		$resource->setBufferAfterMin(15);
		$resource->setCapacity(2);

		// Monday 2026-12-21 is day_of_week = 1.
		$rule = new ResourceAvailabilityRule(1, 99, 1, '09:00', '12:00', minNoticeMin: 30, maxAdvanceDays: 30);
		$blackout = new ResourceBlackout(
			1,
			99,
			new \DateTimeImmutable('2026-12-21T10:00:00Z'),
			new \DateTimeImmutable('2026-12-21T11:00:00Z'),
		);
		$hold = new CapacityHold(
			siteId: 1,
			holdKind: CapacityHold::KIND_RESOURCE_SLOT,
			quantity: 1,
			ownerTokenHash: str_repeat('a', 64),
			expiresAt: new \DateTimeImmutable('2026-12-21T08:00:00Z'),
			resourceId: 99,
			slotStartAt: new \DateTimeImmutable('2026-12-21T11:00:00Z'),
			slotEndAt: new \DateTimeImmutable('2026-12-21T12:00:00Z'),
		);

		$slots = $service->computeSlotsFromData(
			resource: $resource,
			rules: [$rule],
			blackouts: [$blackout],
			holds: [$hold],
			fromUtc: new \DateTimeImmutable('2026-12-21T00:00:00Z'),
			toUtc: new \DateTimeImmutable('2026-12-21T23:59:59Z'),
			nowUtc: new \DateTimeImmutable('2026-12-20T00:00:00Z'),
			tz: $utc,
			utc: $utc,
		);

		// 09:00-10:00 overlaps blackout due to 15-min post buffer (09:00-10:15).
		// 10:00-11:00 is directly blacked out.
		// 11:00-12:00 has 1 remaining out of capacity 2.
		self::assertCount(1, $slots);
		self::assertSame('2026-12-21T11:00:00+00:00', $slots[0]->startAtUtc);
		self::assertSame(1, $slots[0]->remaining);
	}

	public function testEnforcesAsymmetricPostBufferAndIgnoresExpiredHolds(): void
	{
		$service = new ResourceAvailabilityService($this->createStub(EntityManagerInterface::class));
		$utc = new \DateTimeZone('UTC');

		$resource = new BookableResource();
		$resource->setSiteId(1);
		$resource->setSlug('room-b');
		$resource->setSlotDurationMin(60);
		$resource->setBufferBeforeMin(0);
		$resource->setBufferAfterMin(15);
		$resource->setCapacity(1);

		$rule = new ResourceAvailabilityRule(1, 50, 1, '09:00', '12:00', minNoticeMin: 0, maxAdvanceDays: 30);
		$committed = new CapacityHold(
			siteId: 1,
			holdKind: CapacityHold::KIND_RESOURCE_SLOT,
			quantity: 1,
			ownerTokenHash: str_repeat('b', 64),
			expiresAt: new \DateTimeImmutable('2026-12-20T00:00:00Z'),
			resourceId: 50,
			slotStartAt: new \DateTimeImmutable('2026-12-21T09:00:00Z'),
			slotEndAt: new \DateTimeImmutable('2026-12-21T10:00:00Z'),
		);
		$committed->setStatus(CapacityHold::STATUS_COMMITTED);

		$expiredActive = new CapacityHold(
			siteId: 1,
			holdKind: CapacityHold::KIND_RESOURCE_SLOT,
			quantity: 1,
			ownerTokenHash: str_repeat('c', 64),
			expiresAt: new \DateTimeImmutable('2026-12-19T23:00:00Z'),
			resourceId: 50,
			slotStartAt: new \DateTimeImmutable('2026-12-21T11:00:00Z'),
			slotEndAt: new \DateTimeImmutable('2026-12-21T12:00:00Z'),
		);

		$slots = $service->computeSlotsFromData(
			resource: $resource,
			rules: [$rule],
			blackouts: [],
			holds: [$committed, $expiredActive],
			fromUtc: new \DateTimeImmutable('2026-12-21T00:00:00Z'),
			toUtc: new \DateTimeImmutable('2026-12-21T23:59:59Z'),
			nowUtc: new \DateTimeImmutable('2026-12-20T00:00:00Z'),
			tz: $utc,
			utc: $utc,
		);

		// 09:00-10:00 is committed; 10:00-11:00 is blocked by 09:00-10:00's 15m post-buffer;
		// 11:00-12:00 is AVAILABLE because expiredActive expired before nowUtc.
		self::assertCount(1, $slots);
		self::assertSame('2026-12-21T11:00:00+00:00', $slots[0]->startAtUtc);
	}
}
