<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\Extraction;

use iikiti\CMS\Backup\BackupCrypto;
use iikiti\CMS\Transfer\Extraction\SiteAdoptionService;
use iikiti\CMS\Transfer\Extraction\SiteExtractionService;
use PHPUnit\Framework\TestCase;

final class SiteExtractionServiceTest extends TestCase
{
	private string $bundlePath;

	protected function setUp(): void
	{
		$this->bundlePath = sys_get_temp_dir().'/iikiti-ext-'.bin2hex(random_bytes(4)).'.bundle';
	}

	protected function tearDown(): void
	{
		@unlink($this->bundlePath);
	}

	public function testEndToEndExtractAndAdoptRoundTripAndGuards(): void
	{
		$recipientKeys = BackupCrypto::generateKeys();
		$sourceKeys = BackupCrypto::generateKeys();

		$extractor = new SiteExtractionService();
		$extractSummary = $extractor->extractToFile(
			outputPath: $this->bundlePath,
			recipientPublicKey: $recipientKeys['encryptionPublic'],
			instanceSigningKey: $sourceKeys['signingPrivate'],
			schemaVersion: '20261227',
			site: ['uuid' => '01950000-0000-7000-8000-000000000001'],
			records: [['type' => 'template', 'uuid' => '01950000-0000-7000-8000-000000000002']],
			globalDependencies: [['type' => 'content_type', 'slug' => 'article']],
			rawUsers: [[
				'username' => 'bob',
				'password_hash' => '$argon2id$...',
				'mfa_secret' => 'SECRET_MUST_BE_STRIPPED',
				'api_tokens' => ['tok_secret'],
			]],
			enabledPlugins: ['iikiti-design-tokens'],
		);

		self::assertSame(1, $extractSummary['recordCount']);
		self::assertSame(1, $extractSummary['userCount']);

		// Plaintext secret must never appear on disk.
		$diskBytes = (string) file_get_contents($this->bundlePath);
		self::assertStringNotContainsString('SECRET_MUST_BE_STRIPPED', $diskBytes);
		self::assertStringNotContainsString('tok_secret', $diskBytes);

		$adopter = new SiteAdoptionService();
		$report = $adopter->openAndValidate(
			$this->bundlePath,
			$sourceKeys['signingPublic'],
			$recipientKeys['encryptionPublic'],
			$recipientKeys['encryptionPrivate'],
			existingSiteCount: 0,
			existingContentCount: 0,
			installedPlugins: ['iikiti-design-tokens'],
			targetSchemaVersion: '20261227',
		);

		self::assertSame('01950000-0000-7000-8000-000000000001', $report['siteUuid']);
		self::assertSame(1, $report['recordCount']);
		self::assertSame(['bob'], $report['usersRequiringMfaReenrollment']);
		self::assertArrayNotHasKey('mfa_secret', $report['payload']['users'][0]);
		self::assertArrayNotHasKey('api_tokens', $report['payload']['users'][0]);

		// Non-empty target instance must fail closed.
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('not empty');
		$adopter->openAndValidate(
			$this->bundlePath,
			$sourceKeys['signingPublic'],
			$recipientKeys['encryptionPublic'],
			$recipientKeys['encryptionPrivate'],
			existingSiteCount: 1,
			existingContentCount: 3,
			installedPlugins: ['iikiti-design-tokens'],
			targetSchemaVersion: '20261227',
		);
	}
}
