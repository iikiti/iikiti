<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\EcommerceLoyalty;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTier;
use iikiti\Extension\EcommerceLoyalty\Scheduler\ExpireLoyaltyPointsTask;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LoyaltyLifecycleIntegrationTest extends KernelTestCase
{
	public function testFifoRedemptionIdempotencyInlineExpiryAndDebtSettlement(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var LoyaltyLedgerService $ledger */
		$ledger = $container->get(LoyaltyLedgerService::class);
		/** @var ExpireLoyaltyPointsTask $expireTask */
		$expireTask = $container->get(ExpireLoyaltyPointsTask::class);

		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$siteId = 998101;
		$now = new \DateTimeImmutable('2026-12-27T12:00:00+00:00');

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'loyalty-test-'.bin2hex(random_bytes(4)));
		$em->persist($user);
		$em->flush();
		$userId = (int) $user->getId();

		try {
			$lotA = $ledger->credit(
				siteId: $siteId,
				userId: $userId,
				points: 100,
				reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
				idempotencyKey: 'test:lot-a:'.$userId,
				qualifyingPoints: 100,
				expiresAt: $now->modify('+10 days'),
			);
			$lotB = $ledger->credit(
				siteId: $siteId,
				userId: $userId,
				points: 200,
				reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
				idempotencyKey: 'test:lot-b:'.$userId,
				qualifyingPoints: 200,
				expiresAt: null,
			);
			$lotC = $ledger->credit(
				siteId: $siteId,
				userId: $userId,
				points: 50,
				reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
				idempotencyKey: 'test:lot-c:'.$userId,
				qualifyingPoints: 50,
				expiresAt: $now->modify('-1 day'),
			);

			// Idempotent replay returns created=false and does not double-credit.
			$replay = $ledger->creditWithStatus(
				siteId: $siteId,
				userId: $userId,
				points: 100,
				reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
				idempotencyKey: 'test:lot-a:'.$userId,
			);
			self::assertFalse($replay['created']);
			self::assertSame($lotA->getId(), $replay['entry']->getId());

			// Inline expiry guard blocks redeeming 350 pts (only 300 unexpired).
			$threw = false;
			$conn->beginTransaction();
			try {
				$ledger->debitForRedemptionInTransaction(
					siteId: $siteId,
					userId: $userId,
					points: 350,
					idempotencyKey: 'test:redeem-fail:'.$userId,
					referenceType: 'order',
					referenceId: 1001,
					now: $now,
				);
			} catch (\DomainException) {
				$threw = true;
			} finally {
				$conn->rollBack();
			}
			self::assertTrue($threw, 'Expired lot must not be redeemable before the daily cron runs.');

			// Redeem 150 pts => consumes ALL 100 of Lot A + 50 of Lot B.
			$em->wrapInTransaction(fn () => $ledger->debitForRedemptionInTransaction(
				siteId: $siteId,
				userId: $userId,
				points: 150,
				idempotencyKey: 'test:redeem-ok:'.$userId,
				referenceType: 'order',
				referenceId: 1002,
				now: $now,
			));

			$em->clear();
			self::assertSame(0, $em->find(LoyaltyLedgerEntry::class, $lotA->getId())?->getRemainingPoints());
			self::assertSame(150, $em->find(LoyaltyLedgerEntry::class, $lotB->getId())?->getRemainingPoints());
			self::assertSame(50, $em->find(LoyaltyLedgerEntry::class, $lotC->getId())?->getRemainingPoints());

			// Clawback sweeps unswept expired Lot C (50 pts) inline FIRST, then consumes 150 from Lot B and creates 100 debt.
			$clawback = $em->wrapInTransaction(fn () => $ledger->clawbackInTransaction(
				siteId: $siteId,
				userId: $userId,
				clawbackPoints: 250,
				idempotencyKey: 'test:clawback:'.$userId,
				referenceType: 'order',
				referenceId: 1002,
				now: $now,
			));
			self::assertSame(-100, $clawback->getBalanceAfterPoints());
			self::assertSame(100, $clawback->getMetadata()['debtCreated'] ?? null);

			$em->clear();
			self::assertSame(0, $em->find(LoyaltyLedgerEntry::class, $lotC->getId())?->getRemainingPoints());
			// Subsequent expiry sweep is a no-op because clawback already swept Lot C.
			self::assertSame(0, $expireTask->expireDueLots($now));

			// Negative balance blocks redemption.
			$blockedRedeem = false;
			$conn->beginTransaction();
			try {
				$ledger->debitForRedemptionInTransaction(
					siteId: $siteId,
					userId: $userId,
					points: 10,
					idempotencyKey: 'test:redeem-negative:'.$userId,
					referenceType: 'order',
					referenceId: 1003,
					now: $now,
				);
			} catch (\DomainException) {
				$blockedRedeem = true;
			} finally {
				$conn->rollBack();
			}
			self::assertTrue($blockedRedeem, 'Redemption must fail while account balance is negative.');

			// Earn 180 pts => settles 100 debt, creates new lot with remaining_points = 80, balance = +80.
			$recovery = $ledger->credit(
				siteId: $siteId,
				userId: $userId,
				points: 180,
				reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
				idempotencyKey: 'test:recovery:'.$userId,
				qualifyingPoints: 180,
			);
			self::assertSame(80, $recovery->getBalanceAfterPoints());
			self::assertSame(80, $recovery->getRemainingPoints());
			self::assertSame(100, $recovery->getMetadata()['debtSettled'] ?? null);

			// Verify invariant SUM(remaining_points) == max(0, balance_points).
			$account = $ledger->findAccount($siteId, $userId);
			self::assertNotNull($account);
			$remainingSum = (int) $conn->fetchOne(
				sprintf('SELECT COALESCE(SUM(remaining_points), 0) FROM %s.ecommerce_loyalty_ledger WHERE site_id = :s AND account_id = :a', $q),
				['s' => $siteId, 'a' => $account->getId()],
			);
			self::assertSame(max(0, $account->getBalancePoints()), $remainingSum);
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_accounts WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.audit_log_entries WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.object_identity WHERE id = :id', $q), ['id' => $userId]);
		}
	}

	public function testVipTierUpgradeSyncsUserGroupWithoutDisturbingManualMembership(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var LoyaltyLedgerService $ledger */
		$ledger = $container->get(LoyaltyLedgerService::class);
		/** @var LoyaltyTierEvaluatorService $evaluator */
		$evaluator = $container->get(LoyaltyTierEvaluatorService::class);
		/** @var UserGroupMembershipService $memberships */
		$memberships = $container->get(UserGroupMembershipService::class);

		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$siteId = 998102;
		$now = new \DateTimeImmutable();

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'loyalty-vip-'.bin2hex(random_bytes(4)));

		$manualGroup = new UserGroup();
		$manualGroup->setSiteId(0);
		$manualGroup->setCreatorId(0);
		$manualGroup->setCreatedDate($now);
		$manualGroup->setProperties(new ArrayCollection());
		$manualGroup->setProperty('name', 'Manual Group '.bin2hex(random_bytes(3)));

		$vipGroup = new UserGroup();
		$vipGroup->setSiteId(0);
		$vipGroup->setCreatorId(0);
		$vipGroup->setCreatedDate($now);
		$vipGroup->setProperties(new ArrayCollection());
		$vipGroup->setProperty('name', 'VIP Gold '.bin2hex(random_bytes(3)));

		$em->persist($user);
		$em->persist($manualGroup);
		$em->persist($vipGroup);
		$em->flush();

		$userId = (int) $user->getId();
		$manualGroupId = (int) $manualGroup->getId();
		$vipGroupId = (int) $vipGroup->getId();

		try {
			$program = new LoyaltyProgram($siteId);
			$program->setEnabled(true)->setTierBasis(LoyaltyProgram::TIER_BASIS_POINTS)->setTierGraceDays(30);
			$tier = new LoyaltyTier($siteId, 'gold', 'Gold', 1, 500, 15000, $vipGroupId);
			$em->persist($program);
			$em->persist($tier);
			$em->flush();

			$memberships->addManualMembers($manualGroup, [$userId]);

			$ledger->credit(
				siteId: $siteId,
				userId: $userId,
				points: 600,
				reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
				idempotencyKey: 'test:vip-earn:'.$userId,
				qualifyingPoints: 600,
			);

			$resolved = $evaluator->evaluateAndSync($siteId, $userId, now: $now);
			self::assertNotNull($resolved);
			self::assertSame('gold', $resolved->getSlug());

			$memberships->reset();
			$effectiveGroups = $memberships->getEffectiveGroupIdsForUser($userId);
			self::assertContains($manualGroupId, $effectiveGroups);
			self::assertContains($vipGroupId, $effectiveGroups);
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.user_group_memberships WHERE user_id = :u', $q), ['u' => $userId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_accounts WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_tiers WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_programs WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.audit_log_entries WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.object_identity WHERE id IN (:u, :m, :v)', $q), [
				'u' => $userId,
				'm' => $manualGroupId,
				'v' => $vipGroupId,
			]);
		}
	}
}
