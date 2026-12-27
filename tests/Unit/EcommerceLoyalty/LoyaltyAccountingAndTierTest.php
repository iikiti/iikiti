<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceLoyalty;

use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTier;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTierHistory;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use PHPUnit\Framework\TestCase;

final class LoyaltyAccountingAndTierTest extends TestCase
{
	public function testCreditSplitSettlesNegativeDebtFirst(): void
	{
		$positiveStart = LoyaltyLedgerService::computeCreditSplit(200, 50);
		self::assertSame(0, $positiveStart['debtSettled']);
		self::assertSame(50, $positiveStart['remainingPoints']);
		self::assertSame(250, $positiveStart['newBalance']);

		// Partial debt settlement: balance -100, earn +60 => balance -40, remaining 0
		$partial = LoyaltyLedgerService::computeCreditSplit(-100, 60);
		self::assertSame(60, $partial['debtSettled']);
		self::assertSame(0, $partial['remainingPoints']);
		self::assertSame(-40, $partial['newBalance']);

		// Full debt settlement + leftover lot: balance -100, earn +180 => balance +80, remaining 80
		$full = LoyaltyLedgerService::computeCreditSplit(-100, 180);
		self::assertSame(100, $full['debtSettled']);
		self::assertSame(80, $full['remainingPoints']);
		self::assertSame(80, $full['newBalance']);
	}

	public function testTierTransitionUpgradeAndGracePeriodLifecycle(): void
	{
		$now = new \DateTimeImmutable('2026-12-27T12:00:00+00:00');
		$silver = new LoyaltyTier(1, 'silver', 'Silver', 1, 500);
		$gold = new LoyaltyTier(1, 'gold', 'Gold', 2, 1500);

		// Initial qualification
		$qual = LoyaltyTierEvaluatorService::decideTransition(null, $silver, null, 30, $now);
		self::assertSame('upgrade', $qual['transition']);
		self::assertSame(LoyaltyTierHistory::REASON_QUALIFIED, $qual['reason']);
		self::assertNull($qual['graceUntil']);

		// Upgrade Silver -> Gold
		$up = LoyaltyTierEvaluatorService::decideTransition($silver, $gold, $now->modify('+5 days'), 30, $now);
		self::assertSame('upgrade', $up['transition']);
		self::assertSame(LoyaltyTierHistory::REASON_UPGRADED, $up['reason']);
		self::assertNull($up['graceUntil']);

		// Drop below Gold with 30-day grace starts grace timer
		$startGrace = LoyaltyTierEvaluatorService::decideTransition($gold, $silver, null, 30, $now);
		self::assertSame('start_grace', $startGrace['transition']);
		self::assertEquals($now->modify('+30 days'), $startGrace['graceUntil']);

		// While grace active, keep tier
		$keepGrace = LoyaltyTierEvaluatorService::decideTransition($gold, $silver, $now->modify('+10 days'), 30, $now);
		self::assertSame('keep_grace', $keepGrace['transition']);

		// After grace expires, downgrade
		$downgrade = LoyaltyTierEvaluatorService::decideTransition($gold, $silver, $now->modify('-1 hour'), 30, $now);
		self::assertSame('downgrade', $downgrade['transition']);
		self::assertSame(LoyaltyTierHistory::REASON_DOWNGRADED_GRACE_EXPIRED, $downgrade['reason']);

		// Force immediate demotion bypasses grace
		$forced = LoyaltyTierEvaluatorService::decideTransition($gold, $silver, $now->modify('+20 days'), 30, $now, true);
		self::assertSame('downgrade', $forced['transition']);
		self::assertSame(LoyaltyTierHistory::REASON_ADMIN_RECALCULATED, $forced['reason']);
	}

	public function testLoyaltySourceKeyIsAcceptedByUserGroupMembershipService(): void
	{
		$key = UserGroupMembershipService::loyaltySourceKey(42);
		self::assertSame('loyalty:42', $key);
		UserGroupMembershipService::assertValidSourceKey($key);
	}
}
