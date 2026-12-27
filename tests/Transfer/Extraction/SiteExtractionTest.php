<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\Extraction;

use iikiti\CMS\Backup\BackupCrypto;
use iikiti\CMS\Transfer\Extraction\ExtractionUserSanitizer;
use iikiti\CMS\Transfer\Extraction\SiteAdoptionGuard;
use iikiti\CMS\Transfer\Extraction\SiteExtractionBundleCrypto;
use PHPUnit\Framework\TestCase;

final class SiteExtractionTest extends TestCase
{
	public function testUserSanitizerStripsAllAuthArtifactsAndFlagsMfaReenrollment(): void
	{
		$sanitized = ExtractionUserSanitizer::sanitize([
			'username' => 'alice',
			'email' => 'alice@example.com',
			'password_hash' => '$argon2id$v=19$...',
			'mfa_secret' => 'JBSWY3DPEHPK3PXP',
			'webauthn_credentials' => [['id' => 'cred1']],
			'api_tokens' => ['tok_123'],
			'sessions' => ['sess_abc'],
			'connected_account_tokens' => ['gho_xyz'],
		]);

		self::assertSame('alice', $sanitized['username']);
		self::assertSame('$argon2id$v=19$...', $sanitized['password_hash']);
		self::assertTrue($sanitized['requires_mfa_reenrollment']);
		ExtractionUserSanitizer::assertNoLeakedAuthArtifacts($sanitized);
	}

	public function testSealedAndSignedExtractionBundleRoundTripAndTamperRejection(): void
	{
		$recipientKeys = BackupCrypto::generateKeys();
		$sourceKeys = BackupCrypto::generateKeys();
		$wrongSourceKeys = BackupCrypto::generateKeys();

		$payload = [
			'site' => ['uuid' => '01950000-0000-7000-8000-000000000001'],
			'secrets' => ['smtp_password' => 're-sealed-in-memory'],
			'plugins' => ['iikiti-design-tokens'],
		];

		$sealed = SiteExtractionBundleCrypto::sealAndSign($payload, $recipientKeys['encryptionPublic'], $sourceKeys['signingPrivate']);

		$opened = SiteExtractionBundleCrypto::verifyAndOpen(
			$sealed['envelope'],
			$sealed['ciphertext'],
			$sourceKeys['signingPublic'],
			$recipientKeys['encryptionPublic'],
			$recipientKeys['encryptionPrivate'],
		);
		self::assertSame($payload, $opened);

		// Wrong source signing key must fail closed.
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('signature verification failed');
		SiteExtractionBundleCrypto::verifyAndOpen(
			$sealed['envelope'],
			$sealed['ciphertext'],
			$wrongSourceKeys['signingPublic'],
			$recipientKeys['encryptionPublic'],
			$recipientKeys['encryptionPrivate'],
		);
	}

	public function testAdoptionGuardRefusesNonEmptyInstanceAndMissingPlugins(): void
	{
		$guard = new SiteAdoptionGuard();

		$violations = $guard->checkPreconditions(
			existingSiteCount: 1,
			existingContentCount: 5,
			bundlePlugins: ['iikiti-design-tokens', 'iikiti-forms'],
			installedPlugins: ['iikiti-design-tokens'],
			skipPlugins: [],
			sourceSchemaVersion: '20261227',
			targetSchemaVersion: '20261226',
		);

		self::assertCount(3, $violations);
		self::assertStringContainsString('not empty', $violations[0]);
		self::assertStringContainsString('iikiti-forms', $violations[1]);
		self::assertStringContainsString('Schema version mismatch', $violations[2]);

		$ok = $guard->checkPreconditions(0, 0, ['iikiti-design-tokens', 'iikiti-forms'], ['iikiti-design-tokens'], ['iikiti-forms'], '20261227', '20261227');
		self::assertSame([], $ok);
	}
}
