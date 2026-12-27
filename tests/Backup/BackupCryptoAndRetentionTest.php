<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Backup;

use iikiti\CMS\Backup\BackupCrypto;
use iikiti\CMS\Backup\BackupRetentionPlanner;
use iikiti\CMS\Backup\LocalBackupDestination;
use PHPUnit\Framework\TestCase;

final class BackupCryptoAndRetentionTest extends TestCase
{
	public function testEncryptDecryptRoundTripAndTamperRejection(): void
	{
		$keys = BackupCrypto::generateKeys();
		$plaintext = str_repeat("hello encrypted backup world!\n", 5_000); // > 2 secretstream chunks

		$in = fopen('php://temp', 'r+b');
		$enc = fopen('php://temp', 'r+b');
		$dec = fopen('php://temp', 'r+b');
		assert(false !== $in && false !== $enc && false !== $dec);

		fwrite($in, $plaintext);
		rewind($in);

		$meta = BackupCrypto::encryptStream($in, $enc, $keys['encryptionPublic']);
		self::assertSame(strlen($plaintext), $meta['plaintextBytes']);
		self::assertSame(hash('sha256', $plaintext), $meta['plaintextSha256']);

		rewind($enc);
		$outMeta = BackupCrypto::decryptStream($enc, $dec, $keys['encryptionPublic'], $keys['encryptionPrivate'], $meta['plaintextSha256']);
		rewind($dec);

		self::assertSame($plaintext, stream_get_contents($dec));
		self::assertSame($meta['plaintextSha256'], $outMeta['plaintextSha256']);

		// Plaintext SHA mismatch must fail closed.
		rewind($enc);
		$decBad = fopen('php://temp', 'r+b');
		assert(false !== $decBad);
		try {
			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage('SHA-256 mismatch');
			BackupCrypto::decryptStream($enc, $decBad, $keys['encryptionPublic'], $keys['encryptionPrivate'], str_repeat('0', 64));
		} finally {
			fclose($in);
			fclose($enc);
			fclose($dec);
			fclose($decBad);
		}
	}

	public function testManifestSignatureVerificationRejectsTampering(): void
	{
		$keys = BackupCrypto::generateKeys();
		$manifest = ['snapshotId' => '2026-12-27-abc', 'dbSha256' => 'deadbeef'];
		$sig = BackupCrypto::signManifest($manifest, $keys['signingPrivate']);

		self::assertTrue(BackupCrypto::verifyManifest($manifest, $sig, $keys['signingPublic']));

		$tampered = $manifest;
		$tampered['dbSha256'] = 'cafebabe';
		self::assertFalse(BackupCrypto::verifyManifest($tampered, $sig, $keys['signingPublic']));

		// Domain separation: backup signature must not verify under site-extract domain.
		self::assertFalse(BackupCrypto::verifyManifest($manifest, $sig, $keys['signingPublic'], 'iikiti-site-extract-v1:'));
	}

	public function testTrailingBytesAfterFinalTagAreRejected(): void
	{
		$keys = BackupCrypto::generateKeys();
		$in = fopen('php://temp', 'r+b');
		$enc = fopen('php://temp', 'r+b');
		$dec = fopen('php://temp', 'r+b');
		assert(false !== $in && false !== $enc && false !== $dec);

		fwrite($in, 'clean payload');
		rewind($in);
		BackupCrypto::encryptStream($in, $enc, $keys['encryptionPublic']);
		fwrite($enc, 'X'); // append unauthenticated trailing byte
		rewind($enc);

		try {
			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage('trailing bytes');
			BackupCrypto::decryptStream($enc, $dec, $keys['encryptionPublic'], $keys['encryptionPrivate']);
		} finally {
			fclose($in);
			fclose($enc);
			fclose($dec);
		}
	}

	public function testKeyedBlobIdIsDeterministicAndKeyDependent(): void
	{
		$keysA = BackupCrypto::generateKeys();
		$keysB = BackupCrypto::generateKeys();
		$sha = hash('sha256', 'asset-bytes');

		self::assertSame(BackupCrypto::blobId($sha, $keysA['indexKey']), BackupCrypto::blobId($sha, $keysA['indexKey']));
		self::assertNotSame(BackupCrypto::blobId($sha, $keysA['indexKey']), BackupCrypto::blobId($sha, $keysB['indexKey']));
	}

	public function testGfsRetentionAndGracePeriodGarbageCollection(): void
	{
		$planner = new BackupRetentionPlanner();
		$now = new \DateTimeImmutable('2026-12-27T00:00:00Z');
		$snapshots = [];
		for ($d = 0; $d < 10; ++$d) {
			$snapshots[] = ['id' => 'day-'.$d, 'createdAt' => $now->modify(sprintf('-%d days', $d))];
		}

		$pruned = $planner->selectPrunableSnapshots($snapshots, keepDaily: 3, keepWeekly: 1, keepMonthly: 1);
		self::assertContains('day-4', $pruned);
		self::assertNotContains('day-0', $pruned);
		self::assertNotContains('day-1', $pruned);
		self::assertNotContains('day-2', $pruned);

		$gc = $planner->selectGarbageCollectibleBlobs(
			[
				'blob-ref' => $now->modify('-30 days'),
				'blob-recent' => $now->modify('-2 days'),
				'blob-old-unref' => $now->modify('-14 days'),
			],
			['blob-ref'],
			graceDays: 7,
			now: $now,
		);
		self::assertSame(['blob-old-unref'], $gc);
	}

	public function testLocalDestinationRejectsPathTraversal(): void
	{
		$dir = sys_get_temp_dir().'/iikiti-bk-'.bin2hex(random_bytes(4));
		$dest = new LocalBackupDestination($dir);
		$stream = fopen('php://temp', 'r+b');
		assert(false !== $stream);
		fwrite($stream, 'x');
		rewind($stream);

		try {
			$this->expectException(\InvalidArgumentException::class);
			$dest->put('../escape', $stream);
		} finally {
			fclose($stream);
			@rmdir($dir);
		}
	}
}
