<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Privacy;

use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectContributorRegistry;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\Extension\PrivacyDsar\Service\DsarExportPackageBuilder;
use PHPUnit\Framework\TestCase;

final class PrivacySpiAndExportPackageTest extends TestCase
{
	public function testDataSubjectIdentifierNormalizesEmailAndRequiresAtLeastOneId(): void
	{
		$id = new DataSubjectIdentifier(email: '  Alice@Example.COM  ', siteId: 2);
		self::assertSame('alice@example.com', $id->email);
		self::assertTrue($id->hasEmail());
		self::assertFalse($id->isGlobal());

		$this->expectException(\InvalidArgumentException::class);
		new DataSubjectIdentifier();
	}

	public function testRegistrySortsContributorsByPriorityDescThenKeyAsc(): void
	{
		$c1 = $this->makeContributor('core.audit_log', 'core', -200);
		$c2 = $this->makeContributor('iikiti-forms.submissions', 'iikiti-forms', 10);
		$c3 = $this->makeContributor('core.user', 'core', -100);

		$registry = new DataSubjectContributorRegistry([$c1, $c2, $c3]);
		$keys = array_map(static fn (DataSubjectContributorInterface $c): string => $c->getContributorKey(), $registry->all());

		self::assertSame(['iikiti-forms.submissions', 'core.user', 'core.audit_log'], $keys);
	}

	public function testExportPackageBuilderCreatesZipWithManifestAndRedactsSecrets(): void
	{
		$tmpDir = sys_get_temp_dir().'/iikiti-dsar-test-'.bin2hex(random_bytes(4));
		$builder = new DsarExportPackageBuilder($tmpDir);

		try {
			$uuid = '11111111-2222-4333-8444-555555555555';
			$pkg = $builder->build(
				requestUuid: $uuid,
				requestType: 'access',
				siteId: 1,
				results: [
					new DataSubjectExportResult(
						contributorKey: 'core.user',
						pluginSlug: 'core',
						records: [
							'user_profile' => [
								[
									'username' => 'alice',
									'password' => 'super-secret-hash',
									'api_key' => 'sk_live_123',
									'email' => 'alice@example.com',
								],
							],
						],
						recordCount: 1,
					),
				],
				includeAttachments: false,
				maxZipBytes: 10_485_760,
			);

			self::assertSame($uuid.'.zip', $pkg['relativePath']);
			self::assertGreaterThan(0, $pkg['sizeBytes']);

			$abs = $builder->resolveAbsolutePath($pkg['relativePath']);
			self::assertFileExists($abs);

			$zip = new \ZipArchive();
			self::assertTrue(true === $zip->open($abs));
			$userJson = $zip->getFromName('data/core.user.json');
			$manifestJson = $zip->getFromName('manifest.json');
			$summaryHtml = $zip->getFromName('summary.html');
			$zip->close();

			self::assertIsString($userJson);
			self::assertIsString($manifestJson);
			self::assertIsString($summaryHtml);
			self::assertStringNotContainsString('super-secret-hash', $userJson);
			self::assertStringNotContainsString('sk_live_123', $userJson);
			self::assertStringContainsString('[REDACTED]', $userJson);
			self::assertStringContainsString('alice@example.com', $userJson);
		} finally {
			if (is_dir($tmpDir)) {
				$files = glob($tmpDir.'/*');
				if (\is_array($files)) {
					array_map('unlink', $files);
				}
				@rmdir($tmpDir);
			}
		}
	}

	private function makeContributor(string $key, string $slug, int $priority): DataSubjectContributorInterface
	{
		return new class($key, $slug, $priority) implements DataSubjectContributorInterface {
			public function __construct(
				private readonly string $key,
				private readonly string $slug,
				private readonly int $priority,
			) {
			}

			public function getContributorKey(): string
			{
				return $this->key;
			}

			public function getPluginSlug(): string
			{
				return $this->slug;
			}

			public function getLabel(): string
			{
				return $this->key;
			}

			public function getExecutionPriority(): int
			{
				return $this->priority;
			}

			public function getDataCategories(): array
			{
				return [
					new DataSubjectCategoryDescriptor('cat', 'Cat', 'Desc', 30, 1, 365, RetentionAction::DELETE),
				];
			}

			public function exportSubjectData(DataSubjectIdentifier $subject, DataSubjectExportContext $context): DataSubjectExportResult
			{
				return DataSubjectExportResult::empty($this->key, $this->slug);
			}

			public function eraseSubjectData(DataSubjectIdentifier $subject, DataSubjectErasureContext $context): DataSubjectErasureResult
			{
				return new DataSubjectErasureResult($this->key, $this->slug, DataSubjectErasureOutcome::NO_DATA);
			}

			public function pruneExpiredData(string $categoryKey, \DateTimeImmutable $cutoff, ?int $siteId, bool $dryRun): RetentionPruneResult
			{
				return new RetentionPruneResult($this->key, $this->slug, $categoryKey, 0, 0, $dryRun);
			}
		};
	}
}
