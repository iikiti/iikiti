<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\EcommerceLoyalty;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Portal\LoyaltyPortalProvider;
use iikiti\Extension\EcommerceLoyalty\Privacy\LoyaltyDataSubjectContributor;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Tender\LoyaltyPointsCheckoutTender;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LoyaltyCheckoutAndOrderLifecycleTest extends KernelTestCase
{
	public function testCumulativePartialAndSplitTenderRefundsNeverOverRestore(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var LoyaltyLedgerService $ledger */
		$ledger = $container->get(LoyaltyLedgerService::class);
		/** @var LoyaltyPointsCheckoutTender $tender */
		$tender = $container->get(LoyaltyPointsCheckoutTender::class);

		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$siteId = 998201;
		$orderId = 55001;
		$now = new \DateTimeImmutable();

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'loyalty-refund-'.bin2hex(random_bytes(4)));
		$em->persist($user);
		$em->flush();
		$userId = (int) $user->getId();

		try {
			$program = new LoyaltyProgram($siteId);
			$program->setEnabled(true)->setBaseCurrencyCode('USD');
			$em->persist($program);
			$em->flush();

			$ledger->credit($siteId, $userId, 2000, LoyaltyLedgerEntry::REASON_ORDER_EARN, 'refund-test:seed:'.$userId);

			// $100 order paid $80 card + $20 (2000 pts) loyalty tender.
			$em->wrapInTransaction(fn () => $ledger->debitForRedemptionInTransaction(
				siteId: $siteId,
				userId: $userId,
				points: 2000,
				idempotencyKey: 'order_lp:'.$orderId,
				referenceType: 'order',
				referenceId: $orderId,
				metadata: ['appliedMinor' => 2000, 'currencyCode' => 'USD'],
			));

			// Partial refund #1: $25 of $100 (25%) => restore 500 pts (NOT 2000).
			$em->wrapInTransaction(fn () => $tender->refundCumulativeInTransaction(
				siteId: $siteId,
				orderId: $orderId,
				orderTotalMinor: 10000,
				cumulativeRefundedMinor: 2500,
				currencyCode: 'USD',
				idempotencyKey: 'pay_refund:1:2500',
			));
			self::assertSame(500, $ledger->findAccount($siteId, $userId)?->getBalancePoints());

			// Partial refund #2: another $25 (cumulative $50 / 50%) => restore 500 MORE pts (total 1000, NOT 1500).
			$em->wrapInTransaction(fn () => $tender->refundCumulativeInTransaction(
				siteId: $siteId,
				orderId: $orderId,
				orderTotalMinor: 10000,
				cumulativeRefundedMinor: 5000,
				currencyCode: 'USD',
				idempotencyKey: 'pay_refund:1:5000',
			));
			self::assertSame(1000, $ledger->findAccount($siteId, $userId)?->getBalancePoints());

			// Final refund to $100 (100%) => restore remaining 1000 pts (total 2000).
			$em->wrapInTransaction(fn () => $tender->refundCumulativeInTransaction(
				siteId: $siteId,
				orderId: $orderId,
				orderTotalMinor: 10000,
				cumulativeRefundedMinor: 10000,
				currencyCode: 'USD',
				idempotencyKey: 'pay_refund:1:10000',
			));
			self::assertSame(2000, $ledger->findAccount($siteId, $userId)?->getBalancePoints());
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_accounts WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_programs WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.audit_log_entries WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.object_identity WHERE id = :id', $q), ['id' => $userId]);
		}
	}

	public function testPortalZeroDecimalCurrencyAndGlobalDsarExportErasure(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var LoyaltyLedgerService $ledger */
		$ledger = $container->get(LoyaltyLedgerService::class);
		/** @var LoyaltyPortalProvider $portal */
		$portal = $container->get(LoyaltyPortalProvider::class);
		/** @var LoyaltyDataSubjectContributor $dsar */
		$dsar = $container->get(LoyaltyDataSubjectContributor::class);

		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$siteId = 998202;
		$now = new \DateTimeImmutable();

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'loyalty-jpy-'.bin2hex(random_bytes(4)));
		$em->persist($user);
		$em->flush();
		$userId = (int) $user->getId();

		try {
			$program = new LoyaltyProgram($siteId, 'JPY');
			$program->setEnabled(true)->setRedeemPointsPerUnit(1);
			$em->persist($program);
			$em->flush();

			$ledger->credit($siteId, $userId, 500, LoyaltyLedgerEntry::REASON_ORDER_EARN, 'jpy-test:'.$userId);
			$account = $ledger->findAccount($siteId, $userId);
			self::assertNotNull($account);
			$account->setBirthday(6, 15, $now->modify('+365 days'));
			$em->flush();

			$summary = $portal->getCustomerLoyaltySummary($siteId, $userId);
			self::assertNotNull($summary);
			self::assertSame(0, $summary['currencyFractionDigits']);
			self::assertSame('JPY 500', $summary['currencyValueFormatted']);
			self::assertTrue($summary['isBirthdayLocked']);

			// Global DSAR (siteId = 0) must find and erase birthday across sites.
			$subject = new DataSubjectIdentifier(userId: $userId);
			$export = $dsar->exportSubjectData($subject, new DataSubjectExportContext(siteId: 0));
			self::assertGreaterThanOrEqual(2, $export->recordCount);

			$erasure = $dsar->eraseSubjectData($subject, new DataSubjectErasureContext(siteId: 0));
			self::assertSame(1, $erasure->affectedCount);

			$em->clear();
			$reloaded = $ledger->findAccount($siteId, $userId);
			self::assertNotNull($reloaded);
			self::assertNull($reloaded->getBirthMonth());
			self::assertNull($reloaded->getBirthDay());
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_accounts WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_loyalty_programs WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.audit_log_entries WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.object_identity WHERE id = :id', $q), ['id' => $userId]);
		}
	}
}
