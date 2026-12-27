<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup;

use iikiti\CMS\Audit\AuditRecorder;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Process\Process;

/**
 * Orchestrates snapshot-consistent encrypted DB + DAM backups, shallow/deep
 * verification, GFS pruning + grace-period blob GC, and guarded restores.
 */
final class BackupService
{
	public function __construct(
		private readonly LockFactory $lockFactory,
		private readonly BackupRetentionPlanner $retentionPlanner = new BackupRetentionPlanner(),
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * Creates an encrypted, signed backup snapshot at `$destination`.
	 *
	 * @param array{encryptionPublic: string, signingPrivate: string, indexKey: string} $keys
	 * @param array<string, int>                                                        $tableRowCounts
	 * @param list<array{storageKey: string, sha256: string, path: string}>             $assets
	 * @param (callable(resource): void)|null                                           $dumpWriter     optional injectable dumper (defaults to pg_dump)
	 *
	 * @return array<string, mixed> signed snapshot manifest
	 */
	public function create(
		BackupDestinationInterface $destination,
		array $keys,
		string $instanceId = 'default',
		array $tableRowCounts = [],
		array $assets = [],
		?callable $dumpWriter = null,
		?string $databaseUrl = null,
	): array {
		if (1 !== preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/', $instanceId)) {
			throw new \InvalidArgumentException(sprintf('Invalid backup instance ID "%s".', $instanceId));
		}

		$lock = $this->lockFactory->createLock('iikiti.backup', 3600.0);
		if (!$lock->acquire()) {
			throw new \RuntimeException('Another backup operation is already in progress.');
		}

		try {
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$snapshotId = $now->format('Ymd\THis\Z').'-'.bin2hex(random_bytes(4));
			$prefix = sprintf('snapshots/%s/%s', $instanceId, $snapshotId);

			// 1. Stream DB dump through sealed-box secretstream encryption.
			$plainDump = fopen('php://temp', 'r+b');
			$encDump = fopen('php://temp', 'r+b');
			if (false === $plainDump || false === $encDump) {
				throw new \RuntimeException('Unable to allocate temporary backup stream.');
			}

			try {
				if (null !== $dumpWriter) {
					$dumpWriter($plainDump);
				} else {
					$this->runPgDump($plainDump, $databaseUrl);
				}
				rewind($plainDump);
				$dumpMeta = BackupCrypto::encryptStream($plainDump, $encDump, $keys['encryptionPublic']);
				rewind($encDump);
				$destination->put($prefix.'/db.dump.enc', $encDump);
			} finally {
				fclose($plainDump);
				fclose($encDump);
			}

			// 2. Incrementally upload DAM blobs keyed by HMAC-SHA256(indexKey, plaintextSha256).
			$blobIds = [];
			$assetIndex = [];
			$uploadedBlobs = 0;

			foreach ($assets as $asset) {
				$blobId = BackupCrypto::blobId($asset['sha256'], $keys['indexKey']);
				$blobIds[] = $blobId;
				$blobPath = sprintf('blobs/%s.enc', $blobId);
				$size = 0;

				if (!$destination->exists($blobPath) && is_file($asset['path'])) {
					$assetIn = fopen($asset['path'], 'rb');
					$assetEnc = fopen('php://temp', 'r+b');
					if (false !== $assetIn && false !== $assetEnc) {
						try {
							$blobMeta = BackupCrypto::encryptStream($assetIn, $assetEnc, $keys['encryptionPublic']);
							$size = $blobMeta['plaintextBytes'];
							rewind($assetEnc);
							$destination->put($blobPath, $assetEnc);
							++$uploadedBlobs;
						} finally {
							fclose($assetIn);
							fclose($assetEnc);
						}
					}
				} elseif (is_file($asset['path'])) {
					$size = (int) filesize($asset['path']);
				}

				$assetIndex[] = [
					'blobId' => $blobId,
					'sha256' => strtolower($asset['sha256']),
					'size' => $size,
					'storageKey' => $asset['storageKey'],
				];
			}

			sort($blobIds, SORT_STRING);
			$blobIds = array_values(array_unique($blobIds));
			$blobsIdsText = implode("\n", $blobIds).([] !== $blobIds ? "\n" : '');
			$this->putString($destination, $prefix.'/blobs.ids', $blobsIdsText);

			// 3. Encrypt asset index.
			$indexMeta = $this->putEncryptedJson($destination, $prefix.'/assets.index.enc', $assetIndex, $keys['encryptionPublic']);

			// 4. Sign manifest with Ed25519.
			$manifest = [
				'assetIndexCiphertextSha256' => $indexMeta['ciphertextSha256'],
				'assetIndexPlaintextSha256' => $indexMeta['plaintextSha256'],
				'blobCount' => count($blobIds),
				'blobsIdsSha256' => hash('sha256', $blobsIdsText),
				'createdAt' => $now->format(\DateTimeInterface::ATOM),
				'dbCiphertextSha256' => $dumpMeta['ciphertextSha256'],
				'dbPlaintextBytes' => $dumpMeta['plaintextBytes'],
				'dbPlaintextSha256' => $dumpMeta['plaintextSha256'],
				'format' => 'iikiti-backup-v1',
				'instanceId' => $instanceId,
				'snapshotId' => $snapshotId,
				'tableRowCounts' => $tableRowCounts,
				'uploadedBlobs' => $uploadedBlobs,
			];
			$manifest['signature'] = BackupCrypto::signManifest($manifest, $keys['signingPrivate']);
			$this->putString($destination, $prefix.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

			$this->auditRecorder?->record(
				sprintf('Created encrypted backup snapshot "%s" on "%s".', $snapshotId, $destination->getName()),
				'backup_create',
				'backup_snapshot',
				null,
				null,
				['snapshot_id' => $snapshotId, 'destination' => $destination->getName(), 'blobs' => count($blobIds)],
				[],
				null,
				'system',
			);

			return $manifest;
		} finally {
			$lock->release();
		}
	}

	/**
	 * Shallow verification checks Ed25519 signature, ciphertext hashes, `blobs.ids`,
	 * and blob existence (no private key needed). Deep verification also decrypts
	 * the dump and blobs and checks plaintext SHA-256 (fail closed on mismatch).
	 *
	 * @return array{ok: bool, mode: string, snapshotId: string, verifiedBlobs: int}
	 */
	public function verify(
		BackupDestinationInterface $destination,
		string $snapshotPrefix,
		string $signingPublicKey,
		?string $encryptionPublicKey = null,
		?string $encryptionPrivateKey = null,
		bool $deep = false,
	): array {
		$prefix = trim($snapshotPrefix, '/');
		$manifest = $this->readJson($destination, $prefix.'/manifest.json');
		$sig = is_string($manifest['signature'] ?? null) ? $manifest['signature'] : '';
		if (!BackupCrypto::verifyManifest($manifest, $sig, $signingPublicKey)) {
			throw new \RuntimeException('Backup manifest Ed25519 signature verification failed.');
		}

		$blobsIdsContent = $this->readString($destination, $prefix.'/blobs.ids');
		if (!hash_equals((string) ($manifest['blobsIdsSha256'] ?? ''), hash('sha256', $blobsIdsContent))) {
			throw new \RuntimeException('Backup blobs.ids SHA-256 mismatch.');
		}

		$dbCipherSha = $this->hashArtifact($destination, $prefix.'/db.dump.enc');
		if (!hash_equals((string) ($manifest['dbCiphertextSha256'] ?? ''), $dbCipherSha)) {
			throw new \RuntimeException('Backup db.dump.enc ciphertext SHA-256 mismatch.');
		}

		$indexCipherSha = $this->hashArtifact($destination, $prefix.'/assets.index.enc');
		if (!hash_equals((string) ($manifest['assetIndexCiphertextSha256'] ?? ''), $indexCipherSha)) {
			throw new \RuntimeException('Backup assets.index.enc ciphertext SHA-256 mismatch.');
		}

		$blobIds = array_values(array_filter(array_map('trim', explode("\n", $blobsIdsContent)), static fn (string $l): bool => '' !== $l));
		foreach ($blobIds as $blobId) {
			if (!$destination->exists('blobs/'.$blobId.'.enc')) {
				throw new \RuntimeException(sprintf('Referenced backup blob "%s" is missing.', $blobId));
			}
		}

		$verifiedBlobs = count($blobIds);
		if ($deep) {
			if (null === $encryptionPublicKey || null === $encryptionPrivateKey) {
				throw new \InvalidArgumentException('Deep verification requires encryption public and private keys.');
			}
			$this->decryptAndVerifyArtifact(
				$destination,
				$prefix.'/db.dump.enc',
				$encryptionPublicKey,
				$encryptionPrivateKey,
				(string) ($manifest['dbPlaintextSha256'] ?? ''),
			);
			$index = $this->decryptJsonArtifact(
				$destination,
				$prefix.'/assets.index.enc',
				$encryptionPublicKey,
				$encryptionPrivateKey,
				(string) ($manifest['assetIndexPlaintextSha256'] ?? ''),
			);
			foreach ($index as $entry) {
				if (!is_array($entry) || !is_string($entry['blobId'] ?? null) || !is_string($entry['sha256'] ?? null)) {
					continue;
				}
				$this->decryptAndVerifyArtifact(
					$destination,
					'blobs/'.$entry['blobId'].'.enc',
					$encryptionPublicKey,
					$encryptionPrivateKey,
					$entry['sha256'],
				);
			}
		}

		$snapshotId = is_string($manifest['snapshotId'] ?? null) ? $manifest['snapshotId'] : $prefix;
		$this->auditRecorder?->record(
			sprintf('Verified backup snapshot "%s" (%s).', $snapshotId, $deep ? 'deep' : 'shallow'),
			'backup_verify',
			'backup_snapshot',
			null,
			null,
			['snapshot_id' => $snapshotId, 'mode' => $deep ? 'deep' : 'shallow', 'verified_blobs' => $verifiedBlobs],
			[],
			null,
			'system',
		);

		return ['ok' => true, 'mode' => $deep ? 'deep' : 'shallow', 'snapshotId' => $snapshotId, 'verifiedBlobs' => $verifiedBlobs];
	}

	/**
	 * Lists all snapshot prefixes found on `$destination`.
	 *
	 * @return list<array{prefix: string, snapshotId: string, createdAt: \DateTimeImmutable}>
	 */
	public function listSnapshots(BackupDestinationInterface $destination): array
	{
		$snapshots = [];
		foreach ($destination->list('snapshots/') as $path) {
			if (!str_ends_with($path, '/manifest.json')) {
				continue;
			}
			$prefix = substr($path, 0, -strlen('/manifest.json'));
			$manifest = $this->readJson($destination, $path);
			$id = is_string($manifest['snapshotId'] ?? null) ? $manifest['snapshotId'] : basename($prefix);
			$createdAtRaw = is_string($manifest['createdAt'] ?? null) ? $manifest['createdAt'] : 'now';
			$snapshots[] = [
				'prefix' => $prefix,
				'snapshotId' => $id,
				'createdAt' => new \DateTimeImmutable($createdAtRaw),
			];
		}
		usort($snapshots, static fn (array $a, array $b): int => $b['createdAt'] <=> $a['createdAt']);

		return $snapshots;
	}

	/**
	 * Applies GFS retention and deletes unreferenced blobs older than `$graceDays`.
	 *
	 * @return array{prunedSnapshots: int, deletedBlobs: int}
	 */
	public function prune(
		BackupDestinationInterface $destination,
		int $keepDaily = 7,
		int $keepWeekly = 4,
		int $keepMonthly = 12,
		int $graceDays = 7,
	): array {
		$lock = $this->lockFactory->createLock('iikiti.backup', 3600.0);
		if (!$lock->acquire()) {
			throw new \RuntimeException('Another backup operation is already in progress.');
		}

		try {
			$snapshots = $this->listSnapshots($destination);
			$plannerInput = array_map(static fn (array $s): array => ['id' => $s['prefix'], 'createdAt' => $s['createdAt']], $snapshots);
			$toPrune = $this->retentionPlanner->selectPrunableSnapshots($plannerInput, $keepDaily, $keepWeekly, $keepMonthly);
			$pruneSet = array_fill_keys($toPrune, true);

			$referenced = [];
			foreach ($snapshots as $snap) {
				if (isset($pruneSet[$snap['prefix']])) {
					foreach ($destination->list($snap['prefix'].'/') as $file) {
						$destination->delete($file);
					}
					continue;
				}
				if ($destination->exists($snap['prefix'].'/blobs.ids')) {
					$ids = array_filter(array_map('trim', explode("\n", $this->readString($destination, $snap['prefix'].'/blobs.ids'))), static fn (string $l): bool => '' !== $l);
					foreach ($ids as $id) {
						$referenced[] = $id;
					}
				}
			}

			// Fail safe: use real last-modified timestamps, defaulting to now if unknown
			// so recently uploaded unreferenced blobs are never prematurely deleted.
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$allBlobs = [];
			foreach ($destination->list('blobs/') as $blobPath) {
				$blobId = basename($blobPath, '.enc');
				$allBlobs[$blobId] = $destination->lastModified($blobPath) ?? $now;
			}
			$gcBlobs = $this->retentionPlanner->selectGarbageCollectibleBlobs($allBlobs, array_values(array_unique($referenced)), $graceDays, $now);
			foreach ($gcBlobs as $blobId) {
				$destination->delete('blobs/'.$blobId.'.enc');
			}

			return ['prunedSnapshots' => count($toPrune), 'deletedBlobs' => count($gcBlobs)];
		} finally {
			$lock->release();
		}
	}

	/**
	 * Guarded DR restore check: refuses a non-empty target DB unless `$force` AND
	 * `$maintenanceMode` are both true.
	 */
	public function assertRestoreAllowed(int $existingTableCount, bool $force, bool $maintenanceMode): void
	{
		if ($existingTableCount > 0 && (!$force || !$maintenanceMode)) {
			throw new \RuntimeException(sprintf('Refusing to restore into non-empty database (%d tables). Enable maintenance mode and pass --force.', $existingTableCount));
		}
	}

	/** @param resource $output */
	private function runPgDump($output, ?string $databaseUrl): void
	{
		$envDsn = getenv('DATABASE_URL');
		$dsn = $databaseUrl ?? (false !== $envDsn ? $envDsn : '');
		if ('' === $dsn) {
			throw new \RuntimeException('DATABASE_URL is required to run pg_dump.');
		}
		try {
			$uri = new \Uri\Rfc3986\Uri($dsn);
		} catch (\Throwable $e) {
			throw new \RuntimeException('Unable to parse DATABASE_URL: '.$e->getMessage(), 0, $e);
		}

		$args = ['pg_dump', '-Fc', '--no-owner', '--no-acl'];
		$host = $uri->getHost();
		if (null !== $host && '' !== $host) {
			$args[] = '-h';
			$args[] = $host;
		}
		$port = $uri->getPort();
		if (null !== $port) {
			$args[] = '-p';
			$args[] = (string) $port;
		}
		$user = $uri->getRawUsername();
		if (null !== $user && '' !== $user) {
			$args[] = '-U';
			$args[] = rawurldecode($user);
		}
		$path = ltrim($uri->getPath(), '/');
		if ('' !== $path) {
			$args[] = $path;
		}

		$env = [];
		$pass = $uri->getRawPassword();
		if (null !== $pass && '' !== $pass) {
			$env['PGPASSWORD'] = rawurldecode($pass);
		}

		$process = new Process($args, null, $env, null, 3600);
		$process->run(static function (string $type, string $buffer) use ($output): void {
			if (Process::OUT === $type) {
				fwrite($output, $buffer);
			}
		});
		if (!$process->isSuccessful()) {
			throw new \RuntimeException('pg_dump failed: '.trim($process->getErrorOutput()));
		}
	}

	private function putString(BackupDestinationInterface $dest, string $path, string $content): void
	{
		$stream = fopen('php://temp', 'r+b');
		if (false === $stream) {
			throw new \RuntimeException('Unable to allocate temporary stream.');
		}
		try {
			fwrite($stream, $content);
			rewind($stream);
			$dest->put($path, $stream);
		} finally {
			fclose($stream);
		}
	}

	/**
	 * @param array<array-key, mixed> $data
	 *
	 * @return array{plaintextBytes: int, plaintextSha256: string, ciphertextBytes: int, ciphertextSha256: string}
	 */
	private function putEncryptedJson(BackupDestinationInterface $dest, string $path, array $data, string $publicKey): array
	{
		$in = fopen('php://temp', 'r+b');
		$out = fopen('php://temp', 'r+b');
		if (false === $in || false === $out) {
			throw new \RuntimeException('Unable to allocate temporary stream.');
		}
		try {
			fwrite($in, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
			rewind($in);
			$meta = BackupCrypto::encryptStream($in, $out, $publicKey);
			rewind($out);
			$dest->put($path, $out);

			return $meta;
		} finally {
			fclose($in);
			fclose($out);
		}
	}

	private function readString(BackupDestinationInterface $dest, string $path): string
	{
		$stream = $dest->get($path);
		try {
			$content = stream_get_contents($stream);
			if (false === $content) {
				throw new \RuntimeException(sprintf('Unable to read backup artifact "%s".', $path));
			}

			return $content;
		} finally {
			fclose($stream);
		}
	}

	/** @return array<string, mixed> */
	private function readJson(BackupDestinationInterface $dest, string $path): array
	{
		$decoded = json_decode($this->readString($dest, $path), true, 64, JSON_THROW_ON_ERROR);
		if (!is_array($decoded)) {
			throw new \RuntimeException(sprintf('Backup JSON artifact "%s" must decode to an object.', $path));
		}

		return $decoded;
	}

	private function hashArtifact(BackupDestinationInterface $dest, string $path): string
	{
		$stream = $dest->get($path);
		$ctx = hash_init('sha256');
		try {
			while (!feof($stream)) {
				$chunk = fread($stream, 65_536);
				if (false !== $chunk && '' !== $chunk) {
					hash_update($ctx, $chunk);
				}
			}

			return hash_final($ctx);
		} finally {
			fclose($stream);
		}
	}

	private function decryptAndVerifyArtifact(
		BackupDestinationInterface $dest,
		string $path,
		string $pubKey,
		#[\SensitiveParameter]
		string $privKey,
		string $expectedSha,
	): void {
		$in = $dest->get($path);
		$out = fopen('php://temp', 'r+b');
		if (false === $out) {
			fclose($in);
			throw new \RuntimeException('Unable to allocate temporary stream.');
		}
		try {
			BackupCrypto::decryptStream($in, $out, $pubKey, $privKey, $expectedSha);
		} finally {
			fclose($in);
			fclose($out);
		}
	}

	/** @return list<mixed> */
	private function decryptJsonArtifact(
		BackupDestinationInterface $dest,
		string $path,
		string $pubKey,
		#[\SensitiveParameter]
		string $privKey,
		string $expectedSha,
	): array {
		$in = $dest->get($path);
		$out = fopen('php://temp', 'r+b');
		if (false === $out) {
			fclose($in);
			throw new \RuntimeException('Unable to allocate temporary stream.');
		}
		try {
			BackupCrypto::decryptStream($in, $out, $pubKey, $privKey, $expectedSha);
			rewind($out);
			$decoded = json_decode((string) stream_get_contents($out), true, 64, JSON_THROW_ON_ERROR);

			return is_array($decoded) ? array_values($decoded) : [];
		} finally {
			fclose($in);
			fclose($out);
		}
	}
}
