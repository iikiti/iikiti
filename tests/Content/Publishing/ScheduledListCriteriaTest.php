<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Publishing;

use iikiti\CMS\Content\Publishing\ScheduledListCriteria;
use PHPUnit\Framework\TestCase;

final class ScheduledListCriteriaTest extends TestCase
{
	public function testEmptyCriteriaIsEmpty(): void
	{
		self::assertTrue(new ScheduledListCriteria()->isEmpty());
	}

	public function testAnyFilterMakesCriteriaNonEmpty(): void
	{
		self::assertFalse(new ScheduledListCriteria(releaseId: 3)->isEmpty());
		self::assertFalse(new ScheduledListCriteria(locale: 'fr-CA')->isEmpty());
	}

	public function testRejectsRangeEndingBeforeStart(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new ScheduledListCriteria(new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-01'));
	}

	public function testRejectsRangeLongerThanMaximum(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new ScheduledListCriteria(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));
	}

	public function testAcceptsMonthRange(): void
	{
		$criteria = new ScheduledListCriteria(new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2027-01-01'));
		self::assertFalse($criteria->isEmpty());
	}

	public function testRejectsNonPositiveReleaseId(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new ScheduledListCriteria(releaseId: 0);
	}
}
