<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Unit;

use iikiti\Extension\Events\Service\RecurrenceExpander;
use PHPUnit\Framework\TestCase;

final class RecurrenceExpanderTest extends TestCase
{
	private RecurrenceExpander $expander;

	protected function setUp(): void
	{
		$this->expander = new RecurrenceExpander();
	}

	public function testSingleOccurrenceWithoutRrule(): void
	{
		$start = new \DateTimeImmutable('2026-12-20T14:00:00Z');
		$end = new \DateTimeImmutable('2026-12-20T16:00:00Z');

		$occurrences = $this->expander->expand($start, $end, 'UTC', null);

		self::assertCount(1, $occurrences);
		self::assertSame('20261220T140000Z', $occurrences[0]['occurrenceKey']);
		self::assertSame($end->getTimestamp(), $occurrences[0]['endAt']->getTimestamp());
	}

	public function testWeeklyByDayWithCountAndExdate(): void
	{
		$start = new \DateTimeImmutable('2026-12-21T10:00:00Z'); // Monday
		$end = new \DateTimeImmutable('2026-12-21T11:30:00Z');

		$occurrences = $this->expander->expand(
			startAtUtc: $start,
			endAtUtc: $end,
			timezone: 'UTC',
			rrule: 'FREQ=WEEKLY;BYDAY=MO,WE;COUNT=4',
			exdates: ['2026-12-23'], // Exclude Wednesday Dec 23
		);

		self::assertCount(3, $occurrences);
		self::assertSame('20261221T100000Z', $occurrences[0]['occurrenceKey']);
		self::assertSame('20261228T100000Z', $occurrences[1]['occurrenceKey']);
		self::assertSame('20261230T100000Z', $occurrences[2]['occurrenceKey']);
	}

	public function testDstPreservesLocalWallClockTime(): void
	{
		// Before US spring-forward DST transition (2026-03-08 02:00 EST -> 03:00 EDT).
		$tz = new \DateTimeZone('America/New_York');
		$start = new \DateTimeImmutable('2026-03-07 09:00:00', $tz)->setTimezone(new \DateTimeZone('UTC'));
		$end = $start->modify('+1 hour');

		$occurrences = $this->expander->expand($start, $end, 'America/New_York', 'FREQ=DAILY;COUNT=3');

		self::assertCount(3, $occurrences);
		foreach ($occurrences as $occ) {
			self::assertSame('09:00', $occ['startAt']->setTimezone($tz)->format('H:i'));
		}
		// March 7 is EST (UTC-5 -> 14:00Z), March 9 is EDT (UTC-4 -> 13:00Z).
		self::assertSame('14:00', $occurrences[0]['startAt']->format('H:i'));
		self::assertSame('13:00', $occurrences[2]['startAt']->format('H:i'));
	}

	public function testEnforcesMaxOccurrenceCap(): void
	{
		$start = new \DateTimeImmutable('2026-01-01T10:00:00Z');
		$end = $start->modify('+1 hour');

		$occurrences = $this->expander->expand(
			startAtUtc: $start,
			endAtUtc: $end,
			timezone: 'UTC',
			rrule: 'FREQ=DAILY;COUNT=999',
			horizonEndUtc: $start->modify('+3 years'),
		);

		self::assertCount(RecurrenceExpander::MAX_OCCURRENCES, $occurrences);
	}

	public function testRejectsControlCharactersAndUnsupportedFreq(): void
	{
		$start = new \DateTimeImmutable('2026-12-20T10:00:00Z');
		$end = $start->modify('+1 hour');

		$this->expectException(\InvalidArgumentException::class);
		$this->expander->expand($start, $end, 'UTC', "FREQ=DAILY\r\nSUMMARY:Injected");
	}

	public function testPreservesAnchorDayAcrossMonthEnd(): void
	{
		$start = new \DateTimeImmutable('2026-01-31T10:00:00Z');
		$end = $start->modify('+1 hour');

		$occurrences = $this->expander->expand($start, $end, 'UTC', 'FREQ=MONTHLY;COUNT=3');

		self::assertCount(3, $occurrences);
		self::assertSame('2026-01-31', $occurrences[0]['startAt']->format('Y-m-d'));
		self::assertSame('2026-02-28', $occurrences[1]['startAt']->format('Y-m-d'));
		self::assertSame('2026-03-31', $occurrences[2]['startAt']->format('Y-m-d'));
	}

	public function testRejectsUnsupportedOrdinalByDay(): void
	{
		$start = new \DateTimeImmutable('2026-01-01T10:00:00Z');
		$end = $start->modify('+1 hour');

		$this->expectException(\InvalidArgumentException::class);
		$this->expander->expand($start, $end, 'UTC', 'FREQ=MONTHLY;BYDAY=2TU;COUNT=3');
	}
}
