<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Unit;

use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Service\IcsCalendarBuilder;
use PHPUnit\Framework\TestCase;

final class IcsCalendarBuilderTest extends TestCase
{
	private IcsCalendarBuilder $builder;

	protected function setUp(): void
	{
		$this->builder = new IcsCalendarBuilder();
	}

	public function testEscapesSpecialCharactersAndStripsInjections(): void
	{
		$ics = $this->builder->buildCalendar(
			prodId: "-//iikiti//Events//EN\r\nX-EVIL:1",
			vevents: [[
				'uid' => "evt-1@example.com\r\nATTENDEE:evil",
				'summary' => 'Summit, 2026; Keynotes & Labs',
				'startAtUtc' => new \DateTimeImmutable('2026-12-20T14:00:00Z'),
				'endAtUtc' => new \DateTimeImmutable('2026-12-20T16:00:00Z'),
				'description' => "Line 1\nLine 2\\End",
				'location' => 'Room A, Floor 2',
				'status' => 'scheduled',
			]],
		);

		self::assertStringContainsString('SUMMARY:Summit\\, 2026\\; Keynotes & Labs', $ics);
		self::assertStringContainsString('DESCRIPTION:Line 1\\nLine 2\\\\End', $ics);
		self::assertStringContainsString('STATUS:CONFIRMED', $ics);
		self::assertStringContainsString('UID:evt-1@example.comattendeeevil', $ics);
		self::assertStringNotContainsString("\r\nATTENDEE:", $ics);
		self::assertStringNotContainsString("\r\nX-EVIL:", $ics);
	}

	public function testFoldsLongLinesAt75Octets(): void
	{
		$long = 'SUMMARY:'.str_repeat('A', 120);
		$folded = $this->builder->foldLine($long);

		$parts = explode("\r\n", $folded);
		self::assertGreaterThan(1, count($parts));
		self::assertLessThanOrEqual(75, strlen($parts[0]));
		self::assertStringStartsWith(' ', $parts[1]);
	}

	public function testBuildsCancellationCalendar(): void
	{
		$booking = new EventBooking(1, 'BKG-20261220-ABC123', EventBooking::KIND_EVENT_REGISTRATION, 'Jane Doe', 'jane@example.com');
		$ics = $this->builder->buildForBooking(
			booking: $booking,
			title: 'Workshop',
			startAtUtc: new \DateTimeImmutable('2026-12-20T14:00:00Z'),
			endAtUtc: new \DateTimeImmutable('2026-12-20T15:00:00Z'),
			host: 'example.com',
			cancel: true,
		);

		self::assertStringContainsString('METHOD:CANCEL', $ics);
		self::assertStringContainsString('STATUS:CANCELLED', $ics);
		self::assertStringContainsString('UID:booking-BKG-20261220-ABC123@example.com', $ics);
	}
}
