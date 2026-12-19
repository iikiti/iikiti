<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceBopis;

use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\EcommerceBopis\Entity\BopisLocationConfig;
use iikiti\Extension\EcommerceBopis\Service\BopisFulfillmentProvider;
use iikiti\Extension\EcommerceBopis\Service\BopisScheduleResolver;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use PHPUnit\Framework\TestCase;

final class BopisScheduleAndSlotAlignmentTest extends TestCase
{
	public function testGenerateSlotsAlignsToOpenWindowStartNotCallerSeconds(): void
	{
		$evaluator = new StoreHoursEvaluator();
		$tz = new \DateTimeZone('UTC');
		$schedule = new StoreScheduleDefinition(
			timezone: 'UTC',
			weeklyHours: [
				'monday' => [['open' => '09:00', 'close' => '12:00']],
			],
		);

		$slotsA = $evaluator->generateSlots(
			$schedule,
			new \DateTimeImmutable('2026-12-21 09:17:43', $tz),
			new \DateTimeImmutable('2026-12-21 12:00:00', $tz),
			30,
		);
		$slotsB = $evaluator->generateSlots(
			$schedule,
			new \DateTimeImmutable('2026-12-21 09:17:44', $tz),
			new \DateTimeImmutable('2026-12-21 12:00:00', $tz),
			30,
		);

		self::assertNotEmpty($slotsA);
		self::assertSame('09:30:00', $slotsA[0]->start->format('H:i:s'));
		self::assertSame($slotsA[0]->start->getTimestamp(), $slotsB[0]->start->getTimestamp());
		self::assertCount(count($slotsA), $slotsB);
	}

	public function testSpecialHoursRangeHonorsValidThrough(): void
	{
		$location = new BusinessLocation();
		$location->setOpeningHours([
			['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'opens' => '09:00', 'closes' => '17:00'],
		]);
		$location->setTimezone('UTC');
		$location->setSpecialHours([
			['label' => 'Winter Closure', 'validFrom' => '2026-12-24', 'validThrough' => '2026-12-26', 'closed' => true],
		]);

		$config = new BopisLocationConfig(1, 10);
		$schedule = BopisScheduleResolver::resolveWithSettings($config, $location, new StoreSettings(1));
		$evaluator = new StoreHoursEvaluator();

		self::assertFalse($evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-24 12:00:00 UTC'))->isOpen);
		self::assertFalse($evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-25 12:00:00 UTC'))->isOpen);
		self::assertFalse($evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-26 12:00:00 UTC'))->isOpen);
		self::assertTrue($evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-28 12:00:00 UTC'))->isOpen);
	}

	public function testHmacPickupCodeHashIsSiteOrderAndSecretScoped(): void
	{
		$h1 = BopisFulfillmentProvider::hashPickupCode(1, 100, '7k9m-2p4q', 'secret-a');
		$h2 = BopisFulfillmentProvider::hashPickupCode(1, 100, '7K9M2P4Q', 'secret-a');
		$hOtherOrder = BopisFulfillmentProvider::hashPickupCode(1, 101, '7K9M2P4Q', 'secret-a');
		$hOtherSecret = BopisFulfillmentProvider::hashPickupCode(1, 100, '7K9M2P4Q', 'secret-b');

		self::assertSame($h1, $h2);
		self::assertNotSame($h1, $hOtherOrder);
		self::assertNotSame($h1, $hOtherSecret);
	}
}
