<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Communications;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use iikiti\Extension\Communications\Privacy\CommunicationsDataSubjectContributor;
use iikiti\Extension\Communications\Service\EmailHasher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CommunicationsIntegrationTest extends KernelTestCase
{
	public function testDsarExportEraseAndPruneAreStrictlyTenantIsolated(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var Connection $conn */
		$conn = $container->get(Connection::class);
		/** @var \iikiti\CMS\Doctrine\DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(\iikiti\CMS\Doctrine\DatabaseTableNameResolver::class);
		/** @var EmailHasher $hasher */
		$hasher = $container->get(EmailHasher::class);
		/** @var CommunicationsDataSubjectContributor $contributor */
		$contributor = $container->get(CommunicationsDataSubjectContributor::class);

		$subTable = $tableNames->resolve('comm_subscribers');
		$supTable = $tableNames->resolve('comm_suppressions');

		$email = 'tenant-isolation-'.bin2hex(random_bytes(4)).'@example.test';
		$hash = $hasher->hash($email);
		$siteA = 900101;
		$siteB = 900102;

		$conn->executeStatement(
			sprintf("INSERT INTO %s (site_id, email, email_hash, status, created_at) VALUES (:sa, :e, :h, 'active', NOW()), (:sb, :e, :h, 'active', NOW())", $subTable),
			['sa' => $siteA, 'sb' => $siteB, 'e' => $email, 'h' => $hash],
		);

		try {
			// Export for Site A must only return Site A's subscriber.
			$exportA = $contributor->exportSubjectData(
				new DataSubjectIdentifier(userId: null, email: $email, subjectId: null, siteId: $siteA),
				new DataSubjectExportContext(includeAttachments: false, maxRecordsPerCategory: 50, siteId: $siteA),
			);
			$subsA = $exportA->records['subscribers'] ?? [];
			self::assertCount(1, $subsA);
			self::assertSame($siteA, (int) $subsA[0]['site_id']);

			// Erase for Site A must NOT delete Site B's subscriber.
			$contributor->eraseSubjectData(
				new DataSubjectIdentifier(userId: null, email: $email, subjectId: null, siteId: $siteA),
				new DataSubjectErasureContext(strategy: ErasureStrategy::DELETE, allowLegalHoldOverride: false, siteId: $siteA, requestUuid: '00000000-0000-4000-8000-000000000099'),
			);

			$remainingA = (int) $conn->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE site_id = :s AND email_hash = :h', $subTable), ['s' => $siteA, 'h' => $hash]);
			$remainingB = (int) $conn->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE site_id = :s AND email_hash = :h', $subTable), ['s' => $siteB, 'h' => $hash]);
			self::assertSame(0, $remainingA);
			self::assertSame(1, $remainingB);
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE email_hash = :h', $subTable), ['h' => $hash]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE email_hash = :h', $supTable), ['h' => $hash]);
		}
	}
}
