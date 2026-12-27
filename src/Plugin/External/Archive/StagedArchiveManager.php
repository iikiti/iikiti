<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Archive;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\PluginLoader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Manages temporary staged `.zip` plugin uploads with ownership, TTL expiry,
 * magic-byte validation, and SHA-256 checksum tracking.
 */
final class StagedArchiveManager
{
	public const TTL_SECONDS = 1800; // 30 minutes
	private const MAX_GLOBAL_STAGED = 20;
	private const MAX_USER_STAGED = 5;

	private const ZIP_MAGIC = "PK\x03\x04";
	private const ID_PATTERN = '/^[a-f0-9]{32}$/D';

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		#[Autowire('%iikiti.plugin.max_upload_bytes%')]
		private readonly int $maxUploadBytes = 52428800,
	) {
	}

	/**
	 * Validate and stage an uploaded ZIP file path.
	 *
	 * @return array{id: string, path: string, checksum: string, originalFilename: string, expiresAt: string}
	 */
	public function stageFile(string $sourcePath, string $originalFilename, int|string $ownerUserId): array
	{
		$this->pruneExpired();
		$this->assertStagedQuota($ownerUserId);

		if (!is_file($sourcePath)) {
			throw new PluginException('Uploaded plugin archive does not exist.');
		}
		if (!str_ends_with(strtolower($originalFilename), '.zip')) {
			throw new SecurityViolationException('Only .zip plugin archives are accepted.');
		}

		$size = filesize($sourcePath);
		if (false === $size || $size <= 0) {
			throw new PluginException('Uploaded plugin archive is empty.');
		}
		if ($size > $this->maxUploadBytes) {
			throw new SecurityViolationException(sprintf('Uploaded plugin archive exceeds the maximum allowed size (%d bytes).', $this->maxUploadBytes));
		}

		$handle = fopen($sourcePath, 'rb');
		$magic = false !== $handle ? fread($handle, 4) : false;
		if (false !== $handle) {
			fclose($handle);
		}
		if (self::ZIP_MAGIC !== $magic) {
			throw new SecurityViolationException('Uploaded file is not a valid ZIP archive.');
		}

		$cacheDir = $this->cacheDir();
		$id = bin2hex(random_bytes(16));
		$targetZip = $this->zipPath($id);
		if (!@copy($sourcePath, $targetZip)) {
			throw new PluginException(sprintf('Could not stage uploaded archive in "%s".', $cacheDir));
		}

		$hash = hash_file('sha256', $targetZip);
		if (false === $hash) {
			@unlink($targetZip);
			throw new PluginException('Could not compute SHA-256 checksum for staged archive.');
		}

		$checksum = 'sha256:'.strtolower($hash);
		$expiresAt = new \DateTimeImmutable()->modify('+'.self::TTL_SECONDS.' seconds')->format(\DateTimeInterface::ATOM);
		$meta = [
			'id' => $id,
			'userId' => (string) $ownerUserId,
			'originalFilename' => basename($originalFilename),
			'checksum' => $checksum,
			'size' => $size,
			'expiresAt' => $expiresAt,
		];

		if (false === file_put_contents($this->metaPath($id), json_encode($meta, JSON_THROW_ON_ERROR))) {
			@unlink($targetZip);
			throw new PluginException('Could not persist staged archive metadata.');
		}

		return [
			'id' => $id,
			'path' => $targetZip,
			'checksum' => $checksum,
			'originalFilename' => basename($originalFilename),
			'expiresAt' => $expiresAt,
		];
	}

	/**
	 * Load and validate a staged upload's ownership, expiry, and file existence.
	 *
	 * @return array{id: string, path: string, checksum: string, originalFilename: string, userId: string, expiresAt: string}
	 */
	public function getStaged(string $id, int|string $ownerUserId): array
	{
		if (1 !== preg_match(self::ID_PATTERN, $id)) {
			throw new SecurityViolationException('Invalid staged upload identifier.');
		}

		$zipPath = $this->zipPath($id);
		$metaPath = $this->metaPath($id);
		if (!is_file($zipPath) || !is_file($metaPath)) {
			throw new PluginException('Staged plugin archive was not found or has expired.');
		}

		$raw = file_get_contents($metaPath);
		if (false === $raw) {
			throw new PluginException('Could not read staged plugin archive metadata.');
		}
		$meta = json_decode($raw, true);
		if (!is_array($meta) || !isset($meta['expiresAt'], $meta['userId'], $meta['checksum'])) {
			$this->remove($id);
			throw new PluginException('Staged plugin archive metadata is corrupted.');
		}

		try {
			$expiresAt = new \DateTimeImmutable((string) $meta['expiresAt']);
		} catch (\Throwable) {
			$this->remove($id);
			throw new PluginException('Staged plugin archive expiry is invalid.');
		}

		if ($expiresAt < new \DateTimeImmutable()) {
			$this->remove($id);
			throw new PluginException('Staged plugin archive has expired. Please upload it again.');
		}

		if ((string) $meta['userId'] !== (string) $ownerUserId) {
			throw new SecurityViolationException('Staged plugin archive belongs to a different administrator.');
		}

		return [
			'id' => $id,
			'path' => $zipPath,
			'checksum' => (string) $meta['checksum'],
			'originalFilename' => (string) ($meta['originalFilename'] ?? 'plugin.zip'),
			'userId' => (string) $meta['userId'],
			'expiresAt' => (string) $meta['expiresAt'],
		];
	}

	/**
	 * Copy a staged archive to a disposable working zip so preview/install can
	 * safely unlink their package file without destroying the staged copy before
	 * confirmation.
	 *
	 * @return array{id: string, path: string, workingPath: string, checksum: string, originalFilename: string, userId: string, expiresAt: string}
	 */
	public function copyForConsumption(string $id, int|string $ownerUserId): array
	{
		$staged = $this->getStaged($id, $ownerUserId);
		$copyPath = $this->cacheDir().'/pkg-upload-'.bin2hex(random_bytes(8)).'.zip';
		if (!@copy($staged['path'], $copyPath)) {
			throw new PluginException('Could not prepare staged plugin archive for installation.');
		}

		return $staged + ['workingPath' => $copyPath];
	}

	public function remove(string $id): void
	{
		if (1 !== preg_match(self::ID_PATTERN, $id)) {
			return;
		}
		@unlink($this->zipPath($id));
		@unlink($this->metaPath($id));
	}

	public function pruneExpired(): int
	{
		$dir = $this->projectDir.'/'.PluginLoader::CACHE_DIR;
		if (!is_dir($dir)) {
			return 0;
		}

		$now = new \DateTimeImmutable();
		$pruned = 0;
		$files = glob($dir.'/staged-upload-*.meta.json');
		if (!is_array($files)) {
			return 0;
		}

		foreach ($files as $metaFile) {
			$raw = @file_get_contents($metaFile);
			$expired = true;
			if (false !== $raw) {
				$meta = json_decode($raw, true);
				if (is_array($meta) && isset($meta['expiresAt']) && is_string($meta['expiresAt'])) {
					try {
						$expired = new \DateTimeImmutable($meta['expiresAt']) < $now;
					} catch (\Throwable) {
						$expired = true;
					}
				}
			}

			if (!$expired) {
				continue;
			}

			$zipFile = substr($metaFile, 0, -strlen('.meta.json')).'.zip';
			@unlink($zipFile);
			@unlink($metaFile);
			++$pruned;
		}

		return $pruned;
	}

	private function assertStagedQuota(int|string $ownerUserId): void
	{
		$dir = $this->cacheDir();
		$files = glob($dir.'/staged-upload-*.meta.json');
		if (!is_array($files)) {
			return;
		}
		$globalCount = count($files);
		if ($globalCount >= self::MAX_GLOBAL_STAGED) {
			throw new PluginException(sprintf('Maximum concurrent staged plugin uploads (%d) reached. Please complete or wait for existing uploads to expire.', self::MAX_GLOBAL_STAGED));
		}
		$userCount = 0;
		foreach ($files as $metaFile) {
			$raw = @file_get_contents($metaFile);
			if (false === $raw) {
				continue;
			}
			$meta = json_decode($raw, true);
			if (is_array($meta) && (string) ($meta['userId'] ?? '') === (string) $ownerUserId) {
				++$userCount;
			}
		}
		if ($userCount >= self::MAX_USER_STAGED) {
			throw new PluginException(sprintf('You have reached the maximum concurrent staged plugin uploads (%d).', self::MAX_USER_STAGED));
		}
	}

	private function cacheDir(): string
	{
		$dir = $this->projectDir.'/'.PluginLoader::CACHE_DIR;
		if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
			throw new PluginException(sprintf('Could not create plugin cache directory "%s".', $dir));
		}

		return $dir;
	}

	private function zipPath(string $id): string
	{
		return $this->cacheDir().'/staged-upload-'.$id.'.zip';
	}

	private function metaPath(string $id): string
	{
		return $this->cacheDir().'/staged-upload-'.$id.'.meta.json';
	}
}
