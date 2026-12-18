<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Manages protected per-run staging directories, Zip-Slip/Zip-Bomb-safe archive
 * extraction, and byte-offset random-access `records.ndjson` storage (keeping
 * BatchMessage payloads well below the 64 KiB cap).
 */
final readonly class ImportStagingService
{
	public const int MAX_UPLOAD_BYTES = 104_857_600; // 100 MiB
	public const int MAX_ZIP_ENTRIES = 10_000;
	public const int MAX_ZIP_UNCOMPRESSED_BYTES = 536_870_912; // 512 MiB

	private Filesystem $filesystem;

	public function __construct(
		private string $importerStagingRoot,
	) {
		$this->filesystem = new Filesystem();
	}

	public function createRunDir(int $siteId, string $token): string
	{
		$cleaned = preg_replace('/[^a-zA-Z0-9_-]/', '', $token);
		$safeToken = is_string($cleaned) && '' !== $cleaned ? $cleaned : bin2hex(random_bytes(8));
		$dir = sprintf('%s/%d/%s', rtrim($this->importerStagingRoot, '/'), $siteId, $safeToken);
		$this->filesystem->mkdir($dir, 0o700);

		return $dir;
	}

	/**
	 * Copies an uploaded/local file into the staging dir and safely extracts ZIP archives.
	 *
	 * @param list<string> $allowedExtensions
	 *
	 * @return array{primaryFilePath: string, extractedDir: ?string, fingerprint: string}
	 */
	public function stageFile(string $runDir, string $sourcePath, string $originalName, array $allowedExtensions): array
	{
		if (!is_file($sourcePath) || !is_readable($sourcePath)) {
			throw new \InvalidArgumentException('Import source file is missing or unreadable.');
		}
		$size = filesize($sourcePath);
		if (false === $size || $size < 1 || $size > self::MAX_UPLOAD_BYTES) {
			throw new \InvalidArgumentException(sprintf('Import source file must be between 1 byte and %d MiB.', self::MAX_UPLOAD_BYTES / 1_048_576));
		}

		$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
		if ('' === $ext || !in_array($ext, $allowedExtensions, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported file extension ".%s". Allowed: %s.', $ext, implode(', ', $allowedExtensions)));
		}

		$targetPath = $runDir.'/source.'.$ext;
		if (!@copy($sourcePath, $targetPath)) {
			throw new \RuntimeException('Failed to copy import source into staging directory.');
		}
		@chmod($targetPath, 0o600);

		$fingerprint = hash_file('sha256', $targetPath);
		if (false === $fingerprint) {
			throw new \RuntimeException('Failed to compute source file fingerprint.');
		}

		$extractedDir = null;
		if ('zip' === $ext) {
			$extractedDir = $runDir.'/extracted';
			$this->extractZipSafely($targetPath, $extractedDir);
		}

		return [
			'primaryFilePath' => $targetPath,
			'extractedDir' => $extractedDir,
			'fingerprint' => $fingerprint,
		];
	}

	public function extractZipSafely(string $zipPath, string $destinationDir): void
	{
		if (!class_exists(\ZipArchive::class)) {
			throw new \RuntimeException('ZIP archive imports require the PHP ext-zip extension to be installed and enabled.');
		}

		$zip = new \ZipArchive();
		$opened = $zip->open($zipPath);
		if (true !== $opened) {
			throw new \InvalidArgumentException('Unable to open ZIP archive (file may be corrupted or invalid).');
		}

		$this->filesystem->mkdir($destinationDir, 0o700);
		$realDest = realpath($destinationDir);
		if (false === $realDest) {
			$zip->close();
			throw new \RuntimeException('Failed to resolve ZIP extraction directory.');
		}

		try {
			$numFiles = $zip->numFiles;
			if ($numFiles > self::MAX_ZIP_ENTRIES) {
				throw new \InvalidArgumentException(sprintf('ZIP archive contains too many entries (%d; max %d).', $numFiles, self::MAX_ZIP_ENTRIES));
			}

			$totalBytes = 0;
			for ($i = 0; $i < $numFiles; ++$i) {
				$stat = $zip->statIndex($i);
				if (false === $stat) {
					continue;
				}
				$entryName = str_replace('\\', '/', $stat['name']);

				// Reject symlinks (Unix external attributes mode mask S_IFLNK = 0120000).
				$opsys = 0;
				$attr = 0;
				if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && \ZipArchive::OPSYS_UNIX === $opsys) {
					$unixMode = ($attr >> 16) & 0xFFFF;
					if (($unixMode & 0o170000) === 0o120000) {
						throw new \InvalidArgumentException('ZIP archive contains disallowed symbolic links.');
					}
				}

				if (
					'' === $entryName ||
					str_starts_with($entryName, '/') ||
					str_contains($entryName, "\0") ||
					1 === preg_match('/^[A-Za-z]:/', $entryName) ||
					in_array('..', explode('/', $entryName), true)
				) {
					throw new \InvalidArgumentException(sprintf('ZIP archive contains unsafe entry path "%s".', $entryName));
				}

				if (str_ends_with($entryName, '/')) {
					$dirTarget = $realDest.'/'.rtrim($entryName, '/');
					$this->filesystem->mkdir($dirTarget, 0o700);
					continue;
				}

				$targetFile = $realDest.'/'.$entryName;
				$parentDir = dirname($targetFile);
				$this->filesystem->mkdir($parentDir, 0o700);
				$realParent = realpath($parentDir);
				if (false === $realParent || ($realParent !== $realDest && !str_starts_with($realParent, $realDest.DIRECTORY_SEPARATOR))) {
					throw new \InvalidArgumentException(sprintf('ZIP entry "%s" escapes the extraction root.', $entryName));
				}

				$stream = $zip->getStream($stat['name']);
				if (false === $stream) {
					throw new \RuntimeException(sprintf('Unable to read ZIP entry "%s".', $entryName));
				}
				$out = @fopen($targetFile, 'wb');
				if (false === $out) {
					fclose($stream);
					throw new \RuntimeException(sprintf('Unable to write extracted ZIP entry "%s".', $entryName));
				}
				try {
					while (!feof($stream)) {
						$chunk = fread($stream, 65536);
						if (false === $chunk) {
							throw new \RuntimeException(sprintf('Failed reading ZIP entry "%s".', $entryName));
						}
						$totalBytes += strlen($chunk);
						if ($totalBytes > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
							throw new \InvalidArgumentException(sprintf('ZIP archive exceeds maximum uncompressed size (%d MiB).', self::MAX_ZIP_UNCOMPRESSED_BYTES / 1_048_576));
						}
						if ('' !== $chunk && fwrite($out, $chunk) !== strlen($chunk)) {
							throw new \RuntimeException(sprintf('Failed writing extracted ZIP entry "%s".', $entryName));
						}
					}
				} finally {
					fclose($stream);
					fclose($out);
				}
				@chmod($targetFile, 0o600);
			}
		} finally {
			$zip->close();
		}
	}

	/**
	 * Streams NormalizedImportRecord entries into `records.ndjson` and returns
	 * compact byte-offset descriptors suitable for BatchMessage payloads.
	 *
	 * @param iterable<NormalizedImportRecord> $records
	 *
	 * @return list<array{offset: int, length: int, kind: string, sourceId: string, messageKey: string, summary: string, dependsOnKeys: list<string>}>
	 */
	public function writeRecordsNdjson(string $runDir, iterable $records): array
	{
		$path = $this->recordsPath($runDir);
		$handle = @fopen($path, 'wb');
		if (false === $handle) {
			throw new \RuntimeException('Unable to open staging records file for writing.');
		}
		$descriptors = [];
		$offset = 0;
		try {
			foreach ($records as $record) {
				$line = json_encode($record->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
				$length = strlen($line);
				if ($length !== fwrite($handle, $line)) {
					throw new \RuntimeException('Failed to write staged import record.');
				}
				$descriptors[] = [
					'offset' => $offset,
					'length' => $length,
					'kind' => $record->kind,
					'sourceId' => $record->sourceId,
					'messageKey' => $record->messageKey,
					'summary' => $record->summary,
					'dependsOnKeys' => array_values(array_unique($record->dependsOnKeys)),
				];
				$offset += $length;
			}
			fflush($handle);
		} finally {
			fclose($handle);
		}
		@chmod($path, 0o600);

		return $descriptors;
	}

	public function readRecordAt(string $runDir, int $offset, int $length): NormalizedImportRecord
	{
		if ($offset < 0 || $length < 1 || $length > 16_777_216) {
			throw new \InvalidArgumentException('Invalid staged record byte offset or length.');
		}
		$path = $this->recordsPath($runDir);
		$handle = @fopen($path, 'rb');
		if (false === $handle) {
			throw new \RuntimeException('Staged records file is no longer available.');
		}
		try {
			if (0 !== fseek($handle, $offset)) {
				throw new \RuntimeException('Failed seeking into staged records file.');
			}
			$raw = fread($handle, $length);
			if (false === $raw || strlen($raw) !== $length) {
				throw new \RuntimeException('Failed reading staged record.');
			}
		} finally {
			fclose($handle);
		}

		$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($decoded)) {
			throw new \UnexpectedValueException('Staged record payload is malformed.');
		}

		return NormalizedImportRecord::fromArray($decoded);
	}

	public function recordsPath(string $runDir): string
	{
		return rtrim($runDir, '/').'/records.ndjson';
	}

	public function cleanupRunDir(?string $runDir): void
	{
		if (null === $runDir || '' === trim($runDir)) {
			return;
		}
		$realRoot = realpath($this->importerStagingRoot);
		$realDir = realpath($runDir);
		if (false === $realRoot || false === $realDir) {
			return;
		}
		// Never delete outside the configured importer staging root.
		if (!str_starts_with($realDir, $realRoot.DIRECTORY_SEPARATOR)) {
			return;
		}
		$this->filesystem->remove($realDir);
	}

	public function getStagingRoot(): string
	{
		return $this->importerStagingRoot;
	}
}
