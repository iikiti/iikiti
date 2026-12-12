<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Privacy;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Service\DsarEmailCipher;
use iikiti\Extension\PrivacyDsar\Service\DsarExportPackageBuilder;
use iikiti\Extension\PrivacyDsar\Service\DsarOrchestrator;
use iikiti\Extension\PrivacyDsar\Service\DsarRequestManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DsarEndToEndIntegrationTest extends KernelTestCase
{
	public function testCipherAeadTamperDetectionAndProdFallbackBlocking(): void
	{
		self::bootKernel();
		/** @var Connection $conn */
		$conn = self::getContainer()->get(Connection::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = self::getContainer()->get(DatabaseTableNameResolver::class);

		$keyBytes = base64_encode(random_bytes(32));
		$keyring = new SecretsKeyring(['k1' => $keyBytes], 'k1');
		$cipher = new DsarEmailCipher($keyring, $conn, $tableNames, 'prod');

		$uuid = '22222222-3333-4444-8555-666666666666';
		$enc = $cipher->encrypt('Alice@Example.com', 1, $uuid);
		self::assertSame('k1', $enc['keyId']);
		self::assertSame('alice@example.com', $cipher->decrypt($enc['ciphertext'], $enc['keyId'], 1, $uuid));

		// Tampering with AAD (wrong siteId) must fail authentication.
		try {
			$cipher->decrypt($enc['ciphertext'], $enc['keyId'], 2, $uuid);
			self::fail('Expected AAD mismatch to throw UnexpectedValueException.');
		} catch (\UnexpectedValueException) {
			self::addToAssertionCount(1);
		}

		// Unauthenticated dev fallback must be rejected in prod/staging.
		try {
			$cipher->decrypt('plain.'.base64_encode('x@y.com'), '__dev_fallback__', 1, $uuid);
			self::fail('Expected dev fallback ciphertext to be rejected in prod.');
		} catch (\UnexpectedValueException) {
			self::addToAssertionCount(1);
		}
	}

	public function testPublicIntakeVerifyAndExportEndToEnd(): void
	{
		self::bootKernel();
		/** @var DsarRequestManager $manager */
		$manager = self::getContainer()->get(DsarRequestManager::class);
		/** @var DsarOrchestrator $orchestrator */
		$orchestrator = self::getContainer()->get(DsarOrchestrator::class);
		/** @var Connection $conn */
		$conn = self::getContainer()->get(Connection::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = self::getContainer()->get(DatabaseTableNameResolver::class);

		$email = 'dsar-e2e-'.bin2hex(random_bytes(4)).'@example.invalid';
		$created = $manager->createPublicEmailRequest(1, DsarRequest::TYPE_ACCESS, $email, 'test');
		$request = $created['request'];
		$plainToken = $created['plainVerificationToken'];
		self::assertNotNull($plainToken);

		try {
			// Unverified request must not execute.
			$skipped = $orchestrator->execute($request->getRequestUuid());
			self::assertSame(DsarRequest::STATUS_PENDING_VERIFICATION, $skipped->getStatus());

			// Atomic verify returns exact row and consumes token.
			$verified = $manager->verifyPublicToken(1, $plainToken);
			self::assertInstanceOf(DsarRequest::class, $verified);
			self::assertSame($request->getRequestUuid(), $verified->getRequestUuid());
			self::assertNull($manager->verifyPublicToken(1, $plainToken));

			// Execute export and verify ZIP + public download token issued.
			$completed = $orchestrator->execute($request->getRequestUuid());
			self::assertSame(DsarRequest::STATUS_COMPLETED, $completed->getStatus());
			self::assertNotNull($completed->getExportArtifactPath());
			self::assertNotNull($completed->getExportDownloadTokenHash());
			self::assertNotNull($completed->getProofHash());

			// Atomic download slot consumption.
			self::assertTrue($manager->consumeDownloadSlot($completed, 1));
			self::assertFalse($manager->consumeDownloadSlot($completed, 1));
		} finally {
			$conn->executeStatement(
				sprintf('DELETE FROM %s WHERE request_uuid = :uuid', $tableNames->resolve('dsar_requests')),
				['uuid' => $request->getRequestUuid()],
			);
		}
	}

	public function testExportBuilderPreservesStateAndProofTokenWhileRedactingNestedSecrets(): void
	{
		$tmpDir = sys_get_temp_dir().'/iikiti-dsar-redact-'.bin2hex(random_bytes(4));
		$builder = new DsarExportPackageBuilder($tmpDir);
		try {
			$uuid = '33333333-4444-4555-8666-777777777777';
			$pkg = $builder->build(
				requestUuid: $uuid,
				requestType: 'access',
				siteId: 1,
				results: [
					new DataSubjectExportResult(
						contributorKey: 'iikiti-forms.submissions',
						pluginSlug: 'iikiti-forms',
						records: [
							'form_submissions' => [
								[
									'state' => 'completed',
									'proof_token' => 'proof-abc-123',
									'payload' => '{"state":"CA","api_key":"secret-xyz","email":"a@b.com"}',
								],
							],
						],
						recordCount: 1,
					),
				],
				includeAttachments: false,
				maxZipBytes: 10_485_760,
			);
			$zip = new \ZipArchive();
			self::assertTrue(true === $zip->open($builder->resolveAbsolutePath($pkg['relativePath'])));
			$json = (string) $zip->getFromName('data/iikiti-forms.submissions.json');
			$zip->close();

			self::assertStringContainsString('"state": "completed"', $json);
			self::assertStringContainsString('"proof_token": "proof-abc-123"', $json);
			self::assertStringContainsString('"state": "CA"', $json);
			self::assertStringNotContainsString('secret-xyz', $json);
			self::assertStringContainsString('[REDACTED]', $json);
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
}
