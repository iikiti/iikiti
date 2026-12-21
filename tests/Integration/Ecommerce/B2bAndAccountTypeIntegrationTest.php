<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Ecommerce;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceB2b\Entity\B2bApplication;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfq;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfqMessage;
use iikiti\Extension\EcommerceB2b\Privacy\B2bDataSubjectContributor;
use iikiti\Extension\EcommerceB2b\Security\B2bSiteVoter;
use iikiti\Extension\EcommerceB2b\Service\B2bInvoiceService;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContext;
use iikiti\Extension\EcommerceCore\Contract\LineItemPricingContext;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use iikiti\Extension\EcommercePromotions\Entity\AccountTypeAssignment;
use iikiti\Extension\EcommercePromotions\Entity\PriceList;
use iikiti\Extension\EcommercePromotions\Entity\PriceListEntry;
use iikiti\Extension\EcommercePromotions\Service\AccountTypePricingContextProvider;
use iikiti\Extension\EcommercePromotions\Service\PriceListResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class B2bAndAccountTypeIntegrationTest extends KernelTestCase
{
	public function testAccountTypeExpiredDirectAssignmentDoesNotResurrect(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var AccountTypePricingContextProvider $provider */
		$provider = self::getContainer()->get(AccountTypePricingContextProvider::class);

		$siteId = 997101;
		$userId = 997201;
		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_account_type_assignments WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_account_types WHERE site_id = :s', $q), ['s' => $siteId]);

		try {
			$type = new AccountType($siteId, 'vip-'.bin2hex(random_bytes(3)), 'VIP', AccountType::SEGMENT_B2C, 1500, AccountType::STACK_BEST_PRICE);
			$type->setUserGroupId(8881);
			$em->persist($type);
			$em->flush();

			$expired = new AccountTypeAssignment($siteId, $userId, (int) $type->getId(), null, new \DateTimeImmutable('-1 hour'));
			$em->persist($expired);
			$em->flush();

			// Base groups exclude `account_type:*` provenance, so expired assignment must NOT resurrect.
			self::assertNull($provider->resolveContext($siteId, $userId, []));

			// Active assignment merges linked user_group_id in-memory.
			$expired->setExpiresAt(new \DateTimeImmutable('+1 hour'));
			$em->flush();

			$ctx = $provider->resolveContext($siteId, $userId, []);
			self::assertNotNull($ctx);
			self::assertSame($type->getId(), $ctx->accountTypeId);
			self::assertSame([8881], $ctx->userGroupIds);
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_account_type_assignments WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_account_types WHERE site_id = :s', $q), ['s' => $siteId]);
		}
	}

	public function testB2bInvoiceCreditDebitZeroAutoSettleIdempotencyAndVoid(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var B2bInvoiceService $invoiceService */
		$invoiceService = self::getContainer()->get(B2bInvoiceService::class);

		$siteId = 997102;
		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		$this->cleanupB2bSite($conn, $q, $siteId);

		try {
			$company = new B2bCompany($siteId, 'Ledger Co', 'ledger-'.bin2hex(random_bytes(3)), 'USD');
			$company->setNetTermsEnabled(true);
			$company->setCreditLimitMinor(10000);
			$em->persist($company);
			$em->flush();
			$companyId = (int) $company->getId();

			// 1. Zero-dollar invoice auto-settles immediately.
			$zeroInv = $em->wrapInTransaction(fn (): B2bInvoice => $invoiceService->issueForOrderInTransaction(
				$siteId,
				997300,
				$companyId,
				'PO-ZERO',
				'USD',
				30,
				0,
				0,
				0,
				0,
				0,
			));
			self::assertSame(B2bInvoice::STATE_PAID, $zeroInv->getState());

			// 2. Normal invoice debits credit atomically.
			$inv1 = $em->wrapInTransaction(fn (): B2bInvoice => $invoiceService->issueForOrderInTransaction(
				$siteId,
				997301,
				$companyId,
				'PO-1',
				'USD',
				30,
				6000,
				0,
				0,
				0,
				6000,
			));
			$inv1Id = (int) $inv1->getId();
			$inv2 = $em->wrapInTransaction(fn (): B2bInvoice => $invoiceService->issueForOrderInTransaction(
				$siteId,
				997302,
				$companyId,
				'PO-2',
				'USD',
				30,
				4000,
				0,
				0,
				0,
				4000,
			));
			$inv2Id = (int) $inv2->getId();

			// 3. Partial payment + idempotent replay.
			$pay1 = $invoiceService->recordPayment($siteId, $inv1Id, 2500, 'wire', 'idem-pay-1');
			self::assertFalse($pay1['duplicate']);
			$payReplay = $invoiceService->recordPayment($siteId, $inv1Id, 2500, 'wire', 'idem-pay-1');
			self::assertTrue($payReplay['duplicate']);

			// 4. Voiding inv1 releases ONLY remaining unpaid balance (3500).
			$voided = $invoiceService->voidInvoice($siteId, $inv1Id, 'Cancelled order');
			self::assertSame(B2bInvoice::STATE_VOID, $voided->getState());
			$em->clear();
			$reloadedCompany = $em->find(B2bCompany::class, $companyId);
			self::assertNotNull($reloadedCompany);
			self::assertSame(4000, $reloadedCompany->getCreditUsedMinor());

			// 5. Cross-invoice idempotency key reuse rejected (run after non-throwing assertions since wrapInTransaction closes EM on throw).
			try {
				$invoiceService->recordPayment($siteId, $inv2Id, 1000, 'wire', 'idem-pay-1');
				self::fail('Expected cross-invoice idempotency rejection.');
			} catch (\DomainException) {
				self::addToAssertionCount(1);
			}

			// 6. Credit limit exceeded rejected on fresh EM.
			self::bootKernel();
			$freshEm = self::getContainer()->get(EntityManagerInterface::class);
			$freshInvoiceService = self::getContainer()->get(B2bInvoiceService::class);
			try {
				$freshEm->wrapInTransaction(fn (): B2bInvoice => $freshInvoiceService->issueForOrderInTransaction(
					$siteId,
					997303,
					$companyId,
					'PO-3',
					'USD',
					30,
					7000,
					0,
					0,
					0,
					7000,
				));
				self::fail('Expected credit_limit_exceeded exception.');
			} catch (\DomainException $e) {
				self::assertSame('credit_limit_exceeded', $e->getMessage());
			}
		} finally {
			$this->cleanupB2bSite($conn, $q, $siteId);
		}
	}

	public function testB2bDataSubjectContributorScopesExportAndErasureBySite(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = self::getContainer()->get(DatabaseTableNameResolver::class);
		$contributor = new B2bDataSubjectContributor($em->getConnection(), $tableNames, null);

		$siteA = 997103;
		$siteB = 997104;
		$userId = 997203;
		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		$this->cleanupB2bSite($conn, $q, $siteA);
		$this->cleanupB2bSite($conn, $q, $siteB);

		try {
			$compA = new B2bCompany($siteA, 'Site A Co', 'sitea-'.bin2hex(random_bytes(3)), 'USD');
			$compB = new B2bCompany($siteB, 'Site B Co', 'siteb-'.bin2hex(random_bytes(3)), 'USD');
			$em->persist($compA);
			$em->persist($compB);
			$em->flush();

			$memberA = new B2bCompanyMember($siteA, (int) $compA->getId(), $userId, B2bCompanyMember::ROLE_BUYER);
			$memberB = new B2bCompanyMember($siteB, (int) $compB->getId(), $userId, B2bCompanyMember::ROLE_BUYER);
			$em->persist($memberA);
			$em->persist($memberB);

			$rfqA = new B2bRfq($siteA, 'RFQ-A-1', (int) $compA->getId(), $userId, 'USD');
			$rfqB = new B2bRfq($siteB, 'RFQ-B-1', (int) $compB->getId(), $userId, 'USD');
			$em->persist($rfqA);
			$em->persist($rfqB);
			$em->flush();

			$msgA = new B2bRfqMessage((int) $rfqA->getId(), $userId, 'buyer', 'Site A secret message', false);
			$msgB = new B2bRfqMessage((int) $rfqB->getId(), $userId, 'buyer', 'Site B untouched message', false);
			$appA = new B2bApplication($siteA, 'App Co A', 'Alice A', 'alice@example.test', $userId, '555-1234', 'TAX-SECRET-A');
			$em->persist($msgA);
			$em->persist($msgB);
			$em->persist($appA);
			$em->flush();

			$subject = new DataSubjectIdentifier(userId: $userId, email: 'alice@example.test');
			$exportA = $contributor->exportSubjectData($subject, new DataSubjectExportContext(siteId: $siteA));
			self::assertCount(1, $exportA->records['rfq_messages']);
			self::assertSame('Site A secret message', $exportA->records['rfq_messages'][0]['body']);

			$contributor->eraseSubjectData($subject, new DataSubjectErasureContext(siteId: $siteA));
			$em->clear();

			$taxAfter = $conn->fetchOne(sprintf('SELECT tax_id FROM %s.ecommerce_b2b_applications WHERE id = :id', $q), ['id' => $appA->getId()]);
			self::assertNull($taxAfter);
			$msgBAfter = $conn->fetchOne(sprintf('SELECT body FROM %s.ecommerce_b2b_rfq_messages WHERE id = :id', $q), ['id' => $msgB->getId()]);
			self::assertSame('Site B untouched message', $msgBAfter);
		} finally {
			$this->cleanupB2bSite($conn, $q, $siteA);
			$this->cleanupB2bSite($conn, $q, $siteB);
		}
	}

	public function testPriceListResolverAndSemanticsStackingAndScopes(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var PriceListResolver $resolver */
		$resolver = self::getContainer()->get(PriceListResolver::class);

		$siteId = 997105;
		$conn = $em->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$createdTempSettings = false;
		if (null === $conn->fetchOne("SELECT to_regclass('iikiti_iikiti.ecommerce_store_settings')")) {
			$conn->executeStatement(sprintf('CREATE TABLE %s.ecommerce_store_settings (LIKE public.ecommerce_store_settings INCLUDING DEFAULTS)', $q));
			$createdTempSettings = true;
		}
		$conn->executeStatement(sprintf('DELETE FROM %1$s.ecommerce_price_list_entries WHERE price_list_id IN (SELECT id FROM %1$s.ecommerce_price_lists WHERE site_id = :s)', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_price_lists WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_account_types WHERE site_id = :s', $q), ['s' => $siteId]);

		try {
			$acctType = new AccountType($siteId, 'wholesale-pl-'.bin2hex(random_bytes(3)), 'Wholesale PL', AccountType::SEGMENT_B2B, 1000, AccountType::STACK_ON_PRICE_LIST);
			$em->persist($acctType);
			$em->flush();
			$accountTypeId = (int) $acctType->getId();

			$list = new PriceList($siteId, 'Wholesale + Group', 'USD', 100);
			$list->setUserGroupId(10);
			$list->setAccountTypeId($accountTypeId);
			$em->persist($list);
			$em->flush();

			$listId = (int) $list->getId();
			$productEntry = new PriceListEntry(
				priceListId: $listId,
				scopeType: PriceListEntry::SCOPE_PRODUCT,
				scopeId: 50,
				minQuantity: 1,
				discountType: PriceListEntry::DISCOUNT_FIXED_UNIT_PRICE,
				unitPriceMinor: 8000,
			);
			$termEntry = new PriceListEntry(
				priceListId: $listId,
				scopeType: PriceListEntry::SCOPE_TAXONOMY_TERM,
				scopeId: 77,
				minQuantity: 1,
				discountType: PriceListEntry::DISCOUNT_PERCENTAGE_OFF,
				percentageBps: 2500,
			);
			$em->persist($productEntry);
			$em->persist($termEntry);
			$em->flush();

			$resolver->reset();

			// Missing accountTypeId fails closed under AND semantics.
			$missCtx = new LineItemPricingContext($siteId, 999, 1, 'USD', Money::ofMinor(10000, 'USD'), new CustomerPricingContext($siteId, 1, true, [10], null), 50, [77], 10000);
			self::assertNull($resolver->resolveContextualUnitPrice($missCtx));

			// Both userGroupId=10 AND accountTypeId match; taxonomy 25% off = 7500 beats product 8000;
			// stack_on_price_list with 1000 bps (10%) gives 6750.
			$stackCtx = new LineItemPricingContext($siteId, 999, 1, 'USD', Money::ofMinor(10000, 'USD'), new CustomerPricingContext($siteId, 1, true, [10], $accountTypeId, null, null, null, null, 1000, AccountType::STACK_ON_PRICE_LIST), 50, [77], 10000);
			self::assertSame(6750, $resolver->resolveContextualUnitPrice($stackCtx)?->amountMinor);

			// fallback_only keeps price list price (7500) without stacking.
			$fallbackCtx = new LineItemPricingContext($siteId, 999, 1, 'USD', Money::ofMinor(10000, 'USD'), new CustomerPricingContext($siteId, 1, true, [10], $accountTypeId, null, null, null, null, 1000, AccountType::STACK_FALLBACK_ONLY), 50, [77], 10000);
			self::assertSame(7500, $resolver->resolveContextualUnitPrice($fallbackCtx)?->amountMinor);
		} finally {
			$resolver->reset();
			$conn->executeStatement(sprintf('DELETE FROM %1$s.ecommerce_price_list_entries WHERE price_list_id IN (SELECT id FROM %1$s.ecommerce_price_lists WHERE site_id = :s)', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_price_lists WHERE site_id = :s', $q), ['s' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_account_types WHERE site_id = :s', $q), ['s' => $siteId]);
			if ($createdTempSettings) {
				$conn->executeStatement(sprintf('DROP TABLE IF EXISTS %s.ecommerce_store_settings', $q));
			}
		}
	}

	public function testB2bSiteVoterDeniesCrossSiteAndGrantsFinanceRole(): void
	{
		self::bootKernel();
		/** @var B2bSiteVoter $voter */
		$voter = self::getContainer()->get(B2bSiteVoter::class);

		$site = new Site();
		$refSiteId = new \ReflectionProperty($site, 'id');
		$refSiteId->setValue($site, 1);

		$user = new User();
		$rolesProp = new ObjectProperty();
		$rolesProp->setName('roles');
		$rolesProp->setValue([1 => ['ROLE_ECOMMERCE_FINANCE']]);
		$user->getProperties()->set('roles', $rolesProp);
		$token = $this->createStub(TokenInterface::class);
		$token->method('getUser')->willReturn($user);

		SiteRegistry::pushSite($site);
		try {
			self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, 2, [B2bSiteVoter::FINANCE]));
			self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, 1, [B2bSiteVoter::FINANCE]));
			self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, 1, [B2bSiteVoter::MANAGE]));
		} finally {
			SiteRegistry::popSite();
		}
	}

	private function cleanupB2bSite(\Doctrine\DBAL\Connection $conn, string $q, int $siteId): void
	{
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_invoice_payments WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_invoices WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_sequences WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %1$s.ecommerce_b2b_rfq_messages WHERE rfq_id IN (SELECT id FROM %1$s.ecommerce_b2b_rfqs WHERE site_id = :s)', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_rfqs WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_applications WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_company_members WHERE site_id = :s', $q), ['s' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_b2b_companies WHERE site_id = :s', $q), ['s' => $siteId]);
	}
}
