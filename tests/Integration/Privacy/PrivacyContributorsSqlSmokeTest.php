<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Privacy;

use iikiti\CMS\Privacy\DataSubjectContributorRegistry;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Live PostgreSQL smoke test exercising exportSubjectData(), eraseSubjectData(),
 * and pruneExpiredData(dryRun: true) on EVERY registered DataSubjectContributorInterface
 * against real migrated root_test tables to catch SQL/column mismatches immediately.
 */
final class PrivacyContributorsSqlSmokeTest extends KernelTestCase
{
	public function testAllRegisteredContributorsExecuteValidSqlOnPostgres(): void
	{
		self::bootKernel();
		/** @var DataSubjectContributorRegistry $registry */
		$registry = self::getContainer()->get(DataSubjectContributorRegistry::class);

		$contributors = $registry->all();
		self::assertGreaterThanOrEqual(18, \count($contributors));

		// Synthetic non-existent subject so erase is a safe no-op while exercising every SQL query.
		$subject = new DataSubjectIdentifier(
			userId: 999_999_991,
			email: 'dsar-smoke-nonexistent@example.invalid',
			subjectId: 'dsar-smoke-nonexistent-sid',
			siteId: 1,
		);
		$exportCtx = new DataSubjectExportContext(includeAttachments: true, maxRecordsPerCategory: 50, siteId: 1);
		$erasureCtx = new DataSubjectErasureContext(strategy: ErasureStrategy::ANONYMIZE, allowLegalHoldOverride: false, siteId: 1, requestUuid: '00000000-0000-4000-8000-000000000001');
		$cutoff = new \DateTimeImmutable('-30 days', new \DateTimeZone('UTC'));

		foreach ($contributors as $contributor) {
			$exportResult = $contributor->exportSubjectData($subject, $exportCtx);
			self::assertSame($contributor->getContributorKey(), $exportResult->contributorKey);

			$erasureResult = $contributor->eraseSubjectData($subject, $erasureCtx);
			self::assertSame($contributor->getContributorKey(), $erasureResult->contributorKey);

			foreach ($contributor->getDataCategories() as $category) {
				$pruneResult = $contributor->pruneExpiredData($category->categoryKey, $cutoff, 1, true);
				self::assertTrue($pruneResult->dryRun);
				self::assertSame($category->categoryKey, $pruneResult->categoryKey);
			}
		}
	}
}
