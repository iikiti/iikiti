<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceCore;

use iikiti\Extension\EcommerceCore\Schedule\ScheduleClosureRule;
use iikiti\Extension\EcommerceCore\Schedule\ScheduleHolidayRule;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleValidator;
use PHPUnit\Framework\TestCase;

final class StoreHoursEvaluatorTest extends TestCase
{
	private StoreHoursEvaluator $evaluator;
	private StoreScheduleValidator $validator;

	protected function setUp(): void
	{
		$this->evaluator = new StoreHoursEvaluator();
		$this->validator = new StoreScheduleValidator();
	}

	public function testWeeklyHoursAndSplitShifts(): void
	{
		$schedule = new StoreScheduleDefinition(
			timezone: 'America/New_York',
			weeklyHours: [
				'monday' => [
					['open' => '09:00', 'close' => '12:00'],
					['open' => '13:30', 'close' => '17:00'],
				],
			],
		);

		self::assertSame([], $this->validator->validate($schedule));

		// Open during first shift
		$morning = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-21 10:15:00', new \DateTimeZone('America/New_York')));
		self::assertTrue($morning->isOpen);
		self::assertSame('12:00', $morning->currentWindowEnd?->format('H:i'));

		// Closed during lunch break -> next open is 13:30 same day
		$lunch = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-21 12:30:00', new \DateTimeZone('America/New_York')));
		self::assertFalse($lunch->isOpen);
		self::assertSame('outside_hours', $lunch->reason);
		self::assertSame('2026-12-21 13:30', $lunch->nextOpenAt?->format('Y-m-d H:i'));

		// Open during second shift
		$afternoon = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-21 15:00:00', new \DateTimeZone('America/New_York')));
		self::assertTrue($afternoon->isOpen);
	}

	public function testClosureRulesBetweenBeforeAfterAndDateRange(): void
	{
		$schedule = new StoreScheduleDefinition(
			timezone: 'UTC',
			weeklyHours: [
				'monday' => [['open' => '08:00', 'close' => '20:00']],
				'tuesday' => [['open' => '08:00', 'close' => '20:00']],
				'wednesday' => [['open' => '08:00', 'close' => '20:00']],
				'thursday' => [['open' => '08:00', 'close' => '20:00']],
				'friday' => [['open' => '08:00', 'close' => '20:00']],
			],
			closureRules: [
				new ScheduleClosureRule(
					id: 'lunch-cut',
					label: 'Maintenance Window',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_WEEKDAYS,
					timeMode: ScheduleClosureRule::TIME_BETWEEN,
					days: ['monday'],
					startTime: '11:30',
					endTime: '12:45',
				),
				new ScheduleClosureRule(
					id: 'late-open',
					label: 'Late Opening',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_WEEKDAYS,
					timeMode: ScheduleClosureRule::TIME_BEFORE,
					days: ['tuesday'],
					endTime: '10:15',
				),
				new ScheduleClosureRule(
					id: 'early-close',
					label: 'Early Close',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_WEEKDAYS,
					timeMode: ScheduleClosureRule::TIME_AFTER,
					days: ['wednesday'],
					startTime: '16:30',
				),
				new ScheduleClosureRule(
					id: 'renovation',
					label: 'Summer Renovation',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_DATE_RANGE,
					timeMode: ScheduleClosureRule::TIME_ALL_DAY,
					startDate: '2026-07-01',
					endDate: '2026-07-03',
				),
			],
		);

		self::assertSame([], $this->validator->validate($schedule));

		// Monday 12:00 is inside between-closure
		$monClosed = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-21 12:00:00 UTC'));
		self::assertFalse($monClosed->isOpen);
		self::assertSame('closure_rule', $monClosed->reason);
		self::assertSame('Maintenance Window', $monClosed->activeRuleLabel);
		self::assertSame('2026-12-21 12:45', $monClosed->nextOpenAt?->format('Y-m-d H:i'));

		// Tuesday 09:00 is before 10:15
		$tueClosed = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-22 09:00:00 UTC'));
		self::assertFalse($tueClosed->isOpen);
		self::assertSame('2026-12-22 10:15', $tueClosed->nextOpenAt?->format('Y-m-d H:i'));

		// Wednesday 17:00 is after 16:30
		$wedClosed = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-23 17:00:00 UTC'));
		self::assertFalse($wedClosed->isOpen);
		self::assertSame('Early Close', $wedClosed->activeRuleLabel);

		// Date range all-day closure (2026-07-02 is Thursday)
		$julClosed = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-07-02 12:00:00 UTC'));
		self::assertFalse($julClosed->isOpen);
		self::assertSame('Summer Renovation', $julClosed->activeRuleLabel);
		self::assertSame('2026-07-06 08:00', $julClosed->nextOpenAt?->format('Y-m-d H:i'));
	}

	public function testNthWeekdayIsoWeekAndMonthsClosures(): void
	{
		$schedule = new StoreScheduleDefinition(
			timezone: 'UTC',
			weeklyHours: [
				'monday' => [['open' => '09:00', 'close' => '17:00']],
				'friday' => [['open' => '09:00', 'close' => '17:00']],
			],
			closureRules: [
				new ScheduleClosureRule(
					id: 'last-friday',
					label: 'Inventory Count',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_NTH_WEEKDAY_OF_MONTH,
					timeMode: ScheduleClosureRule::TIME_ALL_DAY,
					weekday: 'friday',
					occurrence: -1,
				),
				new ScheduleClosureRule(
					id: 'iso-week-1',
					label: 'New Year Week',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_ISO_WEEKS,
					timeMode: ScheduleClosureRule::TIME_ALL_DAY,
					weeks: [1],
				),
				new ScheduleClosureRule(
					id: 'august-break',
					label: 'August Break',
					enabled: true,
					matchType: ScheduleClosureRule::MATCH_MONTHS,
					timeMode: ScheduleClosureRule::TIME_ALL_DAY,
					months: [8],
				),
			],
		);

		self::assertSame([], $this->validator->validate($schedule));

		// Last Friday of December 2026 is 2026-12-25
		$lastFri = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-25 10:00:00 UTC'));
		self::assertFalse($lastFri->isOpen);
		self::assertSame('Inventory Count', $lastFri->activeRuleLabel);

		// Regular Friday 2026-12-18 is open
		$regFri = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-18 10:00:00 UTC'));
		self::assertTrue($regFri->isOpen);

		// August 2026 Monday 2026-08-03 is closed
		$aug = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-08-03 10:00:00 UTC'));
		self::assertFalse($aug->isOpen);
		self::assertSame('August Break', $aug->activeRuleLabel);
	}

	public function testHolidayClosedAndModifiedHours(): void
	{
		$schedule = new StoreScheduleDefinition(
			timezone: 'America/New_York',
			weeklyHours: [
				'thursday' => [['open' => '09:00', 'close' => '18:00']],
				'friday' => [['open' => '09:00', 'close' => '18:00']],
				'saturday' => [['open' => '10:00', 'close' => '16:00']],
			],
			holidays: [
				new ScheduleHolidayRule(
					id: 'christmas',
					name: 'Christmas Day',
					enabled: true,
					recurrence: ScheduleHolidayRule::RECURRENCE_FIXED_DATE,
					mode: ScheduleHolidayRule::MODE_CLOSED,
					month: 12,
					day: 25,
				),
				new ScheduleHolidayRule(
					id: 'thanksgiving',
					name: 'Thanksgiving',
					enabled: true,
					recurrence: ScheduleHolidayRule::RECURRENCE_FLOATING_NTH_WEEKDAY,
					mode: ScheduleHolidayRule::MODE_CLOSED,
					month: 11,
					weekday: 'thursday',
					occurrence: 4,
				),
				new ScheduleHolidayRule(
					id: 'eve-short',
					name: 'Christmas Eve',
					enabled: true,
					recurrence: ScheduleHolidayRule::RECURRENCE_ONE_OFF,
					mode: ScheduleHolidayRule::MODE_MODIFIED_HOURS,
					date: '2026-12-24',
					hours: [['open' => '09:00', 'close' => '13:00']],
				),
			],
		);

		self::assertSame([], $this->validator->validate($schedule));

		// Christmas Day 2026 (Friday) closed
		$xmas = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-25 11:00:00', new \DateTimeZone('America/New_York')));
		self::assertFalse($xmas->isOpen);
		self::assertSame('holiday', $xmas->reason);
		self::assertSame('Christmas Day', $xmas->activeRuleLabel);

		// Christmas Eve 2026 (Thursday) open at 11:00, closed at 14:00
		$eveOpen = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-24 11:00:00', new \DateTimeZone('America/New_York')));
		self::assertTrue($eveOpen->isOpen);
		self::assertSame('13:00', $eveOpen->currentWindowEnd?->format('H:i'));

		$eveClosed = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-24 14:00:00', new \DateTimeZone('America/New_York')));
		self::assertFalse($eveClosed->isOpen);
		self::assertSame('outside_holiday_hours', $eveClosed->reason);

		// US Thanksgiving 2026 is Thursday Nov 26 (4th Thursday)
		$thx = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-11-26 12:00:00', new \DateTimeZone('America/New_York')));
		self::assertFalse($thx->isOpen);
		self::assertSame('Thanksgiving', $thx->activeRuleLabel);
	}

	public function testAlwaysClosedLookaheadTerminatesCleanly(): void
	{
		$schedule = new StoreScheduleDefinition(timezone: 'UTC', weeklyHours: []);
		$result = $this->evaluator->evaluate($schedule, new \DateTimeImmutable('2026-12-19 12:00:00 UTC'));

		self::assertFalse($result->isOpen);
		self::assertNull($result->nextOpenAt);
	}

	public function testGenerateSlotsAcrossDstFallBackDeduplicatesUtcTimestamps(): void
	{
		$tz = new \DateTimeZone('America/New_York');
		$schedule = new StoreScheduleDefinition(
			timezone: 'America/New_York',
			weeklyHours: [
				'sunday' => [['open' => '00:00', 'close' => '04:00']],
			],
		);

		// 2026-11-01 is US DST fall-back day (01:00-02:00 occurs twice)
		$slots = $this->evaluator->generateSlots(
			$schedule,
			new \DateTimeImmutable('2026-11-01 00:00:00', $tz),
			new \DateTimeImmutable('2026-11-01 04:00:00', $tz),
			30,
		);

		$seenKeys = [];
		foreach ($slots as $slot) {
			self::assertGreaterThan($slot->start->getTimestamp(), $slot->end->getTimestamp());
			$key = $slot->start->getTimestamp().':'.$slot->end->getTimestamp();
			self::assertArrayNotHasKey($key, $seenKeys);
			$seenKeys[$key] = true;
		}
		// 5 elapsed real hours between 00:00 EDT and 04:00 EST = 10 half-hour slots
		self::assertCount(10, $slots);
	}

	public function testValidatorRejectsInvalidTimezoneAndOverlappingWindows(): void
	{
		$invalid = new StoreScheduleDefinition(
			timezone: 'Mars/Olympus_Mons',
			weeklyHours: [
				'monday' => [
					['open' => '09:00', 'close' => '13:00'],
					['open' => '12:00', 'close' => '17:00'],
				],
			],
		);

		$errors = $this->validator->validate($invalid);
		self::assertCount(2, $errors);
	}
}
