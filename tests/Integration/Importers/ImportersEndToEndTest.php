<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Importers;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchJobFinishedEvent;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Importers\Driver\ImporterDriverRegistry;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Entity\ImportRun;
use iikiti\Extension\Importers\EventSubscriber\ImportStagingCleanupListener;
use iikiti\Extension\Importers\Service\ImportCredentialVault;
use iikiti\Extension\Importers\Service\ImportPreviewService;
use iikiti\Extension\Importers\Service\ImportStagingService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ImportersEndToEndTest extends KernelTestCase
{
	private string $tmpDir;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-imp-int-'.bin2hex(random_bytes(4));
		new Filesystem()->mkdir($this->tmpDir);
	}

	protected function tearDown(): void
	{
		new Filesystem()->remove($this->tmpDir);
		parent::tearDown();
	}

	public function testDriverRegistryAndDryRunPreviewPerformZeroDbMutations(): void
	{
		self::bootKernel();
		$container = static::getContainer();

		/** @var ImporterDriverRegistry $registry */
		$registry = $container->get(ImporterDriverRegistry::class);
		self::assertTrue($registry->has('wordpress_wxr'));
		self::assertTrue($registry->has('drupal'));
		self::assertTrue($registry->has('markdown'));
		self::assertTrue($registry->has('csv'));

		$md = "---\ntitle: Dry Run Doc\nslug: dry-run-doc\ntags:\n  - migration\naliases:\n  - /old-dry-run\n---\n\n# Welcome\n\nDry run body.\n";
		$path = $this->tmpDir.'/doc.md';
		file_put_contents($path, $md);

		$site = new Site();
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, 999991);

		/** @var Connection $conn */
		$conn = $container->get(Connection::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);
		$beforePages = (int) $conn->fetchOne($tableNames->qualifySql("SELECT COUNT(*) FROM object_lookup WHERE site_id = 999991 AND type = 'page'"));

		/** @var ImportPreviewService $previewService */
		$previewService = $container->get(ImportPreviewService::class);
		$preview = $previewService->preview(
			'markdown',
			new ImportSource('upload', $this->tmpDir, $path),
			new ImportMapping(),
			new ImportOptions(bodyMode: ImportOptions::BODY_MODE_BLOCKS, createRedirects: true),
			$site,
		);

		self::assertTrue($preview['dryRun']);
		self::assertSame(1, $preview['counts']['content']);
		self::assertSame(1, $preview['counts']['taxonomies']);
		self::assertSame(1, $preview['counts']['taxonomyTerms']);
		self::assertSame(1, $preview['counts']['redirects']);
		self::assertSame(['heading', 'text'], $preview['samples'][0]['blockTypes']);
		self::assertSame('/old-dry-run', $preview['plannedRedirects'][0]['oldPath']);

		$afterPages = (int) $conn->fetchOne($tableNames->qualifySql("SELECT COUNT(*) FROM object_lookup WHERE site_id = 999991 AND type = 'page'"));
		self::assertSame($beforePages, $afterPages);
	}

	public function testCredentialVaultEncryptsDecryptsAndCleansUp(): void
	{
		self::bootKernel();
		$container = static::getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var ImportCredentialVault $vault */
		$vault = $container->get(ImportCredentialVault::class);

		$run = new ImportRun(999992, 'drupal', 'remote_url', 'https://legacy.example.com', hash('sha256', 'cred-test'), 0);
		$em->persist($run);
		$em->flush();
		$runId = $run->getId();
		self::assertNotNull($runId);

		try {
			$vault->store(999992, $runId, 'Bearer secret-token-value');
			self::assertSame('Bearer secret-token-value', $vault->get(999992, $runId));

			// Cross-site AAD mismatch must fail decryption.
			$aadFailed = false;
			try {
				$vault->get(999999, $runId);
			} catch (\Throwable) {
				$aadFailed = true;
			}
			self::assertTrue($aadFailed, 'Cross-site AAD mismatch must reject decryption.');

			$vault->delete($runId);
			self::assertNull($vault->get(999992, $runId));

			// pruneExpired removes credentials even when staging_dir is null.
			$vault->store(999992, $runId, 'Bearer stale-token');
			$run->setExpiresAt(new \DateTimeImmutable('-2 hours', new \DateTimeZone('UTC')));
			$em->flush();
			self::assertSame(1, $vault->pruneExpired(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
			self::assertNull($vault->get(999992, $runId));
		} finally {
			$em->remove($run);
			$em->flush();
		}
	}

	public function testStagingCleanupListenerWipesCredsAndRespectsRetryRetention(): void
	{
		self::bootKernel();
		$container = static::getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var ImportStagingService $staging */
		$staging = $container->get(ImportStagingService::class);
		/** @var ImportCredentialVault $vault */
		$vault = $container->get(ImportCredentialVault::class);
		/** @var ImportStagingCleanupListener $listener */
		$listener = $container->get(ImportStagingCleanupListener::class);

		$runCompleted = null;
		$runFailed = null;
		$jobCompleted = null;
		$jobFailed = null;
		$dir1 = null;
		$dir2 = null;

		try {
			// Case 1: Completed -> creds wiped AND staging dir removed
			$dir1 = $staging->createRunDir(999993, 'done_'.bin2hex(random_bytes(3)));
			file_put_contents($dir1.'/records.ndjson', "{}\n");
			$jobCompleted = new BatchJob('Imp done', 'importers.import_run', 999993, 0, 3, true);
			$em->persist($jobCompleted);
			$runCompleted = new ImportRun(999993, 'csv', 'upload', 'a.csv', hash('sha256', 'a'), 0);
			$runCompleted->setStagingDir($dir1);
			$em->persist($runCompleted);
			$em->flush();
			$runCompleted->setBatchJobId((int) $jobCompleted->getId());
			$em->flush();
			$vault->store(999993, (int) $runCompleted->getId(), 'Bearer done-token');

			$listener->onBatchFinished(new BatchJobFinishedEvent((int) $jobCompleted->getId(), BatchJob::STATUS_COMPLETED));
			$em->clear();

			$reloaded1 = $em->find(ImportRun::class, $runCompleted->getId());
			self::assertNotNull($reloaded1);
			self::assertSame(ImportRun::STATUS_COMPLETED, $reloaded1->getStatus());
			self::assertNull($reloaded1->getStagingDir());
			self::assertDirectoryDoesNotExist($dir1);
			self::assertNull($vault->get(999993, (int) $reloaded1->getId()));

			// Case 2: Failed -> creds wiped, staging dir RETAINED for retryFailed()
			$dir2 = $staging->createRunDir(999993, 'fail_'.bin2hex(random_bytes(3)));
			file_put_contents($dir2.'/records.ndjson', "{}\n");
			$jobFailed = new BatchJob('Imp fail', 'importers.import_run', 999993, 0, 3, true);
			$em->persist($jobFailed);
			$runFailed = new ImportRun(999993, 'csv', 'upload', 'b.csv', hash('sha256', 'b'), 0);
			$runFailed->setStagingDir($dir2);
			$em->persist($runFailed);
			$em->flush();
			$runFailed->setBatchJobId((int) $jobFailed->getId());
			$em->flush();
			$vault->store(999993, (int) $runFailed->getId(), 'Bearer fail-token');

			$listener->onBatchFinished(new BatchJobFinishedEvent((int) $jobFailed->getId(), BatchJob::STATUS_FAILED));
			$em->clear();

			$reloaded2 = $em->find(ImportRun::class, $runFailed->getId());
			self::assertNotNull($reloaded2);
			self::assertSame(ImportRun::STATUS_FAILED, $reloaded2->getStatus());
			self::assertSame($dir2, $reloaded2->getStagingDir());
			self::assertDirectoryExists($dir2);
			self::assertNull($vault->get(999993, (int) $reloaded2->getId()));
			$staging->cleanupRunDir($dir2);
		} finally {
			if (is_string($dir1)) {
				$staging->cleanupRunDir($dir1);
			}
			if (is_string($dir2)) {
				$staging->cleanupRunDir($dir2);
			}
			/** @var Connection $conn */
			$conn = $container->get(Connection::class);
			/** @var DatabaseTableNameResolver $tableNames */
			$tableNames = $container->get(DatabaseTableNameResolver::class);
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM import_runs WHERE site_id = 999993'));
			$conn->executeStatement($tableNames->qualifySql('DELETE FROM batch_jobs WHERE site_id = 999993'));
		}
	}
}
