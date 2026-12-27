<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Backup;

use iikiti\CMS\Backup\BackupCrypto;
use iikiti\CMS\Backup\BackupService;
use iikiti\CMS\Backup\LocalBackupDestination;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class BackupServiceTest extends TestCase
{
	private string $tmpDir;
	private string $assetPath;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-bk-svc-'.bin2hex(random_bytes(4));
		mkdir($this->tmpDir, 0o775, true);
		$this->assetPath = $this->tmpDir.'/sample.bin';
		file_put_contents($this->assetPath, 'dam-asset-content-123');
	}

	protected function tearDown(): void
	{
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($it as $item) {
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($this->tmpDir);
	}

	public function testCreateShallowAndDeepVerifyAndIncrementalDedupe(): void
	{
		$keys = BackupCrypto::generateKeys();
		$dest = new LocalBackupDestination($this->tmpDir.'/repo');
		$service = new BackupService(new LockFactory(new InMemoryStore()));
		$sha = hash_file('sha256', $this->assetPath);
		assert(false !== $sha);

		$dumpFn = static function ($stream): void {
			fwrite($stream, 'fake-pg-dump-payload');
		};

		$m1 = $service->create($dest, $keys, 'prod', ['objects' => 42], [
			['storageKey' => 'a/1.bin', 'sha256' => $sha, 'path' => $this->assetPath],
		], $dumpFn);
		self::assertSame(1, $m1['uploadedBlobs']);

		// Second snapshot skips already-uploaded blob.
		$m2 = $service->create($dest, $keys, 'prod', ['objects' => 43], [
			['storageKey' => 'a/1.bin', 'sha256' => $sha, 'path' => $this->assetPath],
		], $dumpFn);
		self::assertSame(0, $m2['uploadedBlobs']);

		$prefix = 'snapshots/prod/'.$m1['snapshotId'];
		$shallow = $service->verify($dest, $prefix, $keys['signingPublic']);
		self::assertTrue($shallow['ok']);
		self::assertSame('shallow', $shallow['mode']);

		$deep = $service->verify($dest, $prefix, $keys['signingPublic'], $keys['encryptionPublic'], $keys['encryptionPrivate'], deep: true);
		self::assertTrue($deep['ok']);
		self::assertSame('deep', $deep['mode']);
		self::assertSame(1, $deep['verifiedBlobs']);
	}

	public function testRestoreGuardRefusesNonEmptyDatabaseWithoutForceAndMaintenanceMode(): void
	{
		$service = new BackupService(new LockFactory(new InMemoryStore()));
		$service->assertRestoreAllowed(0, false, false);
		$service->assertRestoreAllowed(10, true, true);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('non-empty database');
		$service->assertRestoreAllowed(10, true, false);
	}

	public function testShallowVerifyDetectsTamperedAssetIndexAndPruneSparesRecentBlob(): void
	{
		$keys = BackupCrypto::generateKeys();
		$dest = new LocalBackupDestination($this->tmpDir.'/repo-neg');
		$service = new BackupService(new LockFactory(new InMemoryStore()));

		$manifest = $service->create($dest, $keys, 'prod', [], [], static function ($s): void {
			fwrite($s, 'dump');
		});
		$prefix = 'snapshots/prod/'.$manifest['snapshotId'];

		// Create a freshly uploaded unreferenced blob — grace period must spare it.
		$recentBlobPath = 'blobs/'.str_repeat('a', 64).'.enc';
		$stream = fopen('php://temp', 'r+b');
		assert(false !== $stream);
		fwrite($stream, 'fresh-blob');
		rewind($stream);
		$dest->put($recentBlobPath, $stream);
		fclose($stream);

		$pruned = $service->prune($dest, keepDaily: 7, keepWeekly: 4, keepMonthly: 12, graceDays: 7);
		self::assertSame(0, $pruned['deletedBlobs']);
		self::assertTrue($dest->exists($recentBlobPath));

		// Tampering assets.index.enc must fail shallow verify.
		$tampered = fopen('php://temp', 'r+b');
		assert(false !== $tampered);
		fwrite($tampered, 'tampered');
		rewind($tampered);
		$dest->put($prefix.'/assets.index.enc', $tampered);
		fclose($tampered);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('assets.index.enc ciphertext SHA-256 mismatch');
		$service->verify($dest, $prefix, $keys['signingPublic']);
	}
}
