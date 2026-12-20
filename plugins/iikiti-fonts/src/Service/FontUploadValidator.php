<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\CMS\Malware\MalwareDetectedException;
use iikiti\CMS\Malware\UploadMalwareScannerInterface;
use iikiti\CMS\Malware\UploadScanContext;
use iikiti\CMS\Malware\UploadScanDecision;
use iikiti\Extension\Fonts\Model\ValidatedFontFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Hardened validator for font uploads and `.zip` font packs.
 *
 * Enforces strict file-size, entry-count, cumulative uncompressed byte caps,
 * rejects path traversal / symlinks / dotfiles, and verifies magic bytes.
 */
final readonly class FontUploadValidator
{
	public const int MAX_FONT_BYTES = 10_485_760; // 10 MiB
	public const int MAX_ZIP_FILES = 50;
	public const int MAX_TOTAL_FILES = 50;
	public const int MAX_ZIP_UNCOMPRESSED_BYTES = 52_428_800; // 50 MiB

	/** @var list<string> */
	public const array ALLOWED_EXTENSIONS = ['woff2', 'ttf', 'otf', 'woff'];

	public function __construct(
		private ?UploadMalwareScannerInterface $malwareScanner = null,
	) {
	}

	/**
	 * @param list<UploadedFile> $uploads
	 *
	 * @return list<ValidatedFontFile>
	 */
	public function validateUploads(array $uploads): array
	{
		if ([] === $uploads) {
			throw new \InvalidArgumentException('No font files were uploaded.');
		}

		$files = [];
		$totalBytes = 0;

		foreach ($uploads as $upload) {
			if (!$upload->isValid()) {
				throw new \InvalidArgumentException(sprintf('Upload failed for "%s": %s', $upload->getClientOriginalName(), $upload->getErrorMessage()));
			}

			$originalName = $this->sanitizeFilename($upload->getClientOriginalName());
			$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
			$path = $upload->getPathname();

			if ('zip' === $ext) {
				$extracted = $this->extractZip($path, $originalName, $totalBytes, count($files));
				foreach ($extracted as $entry) {
					$files[] = $entry;
				}
				continue;
			}

			if (count($files) >= self::MAX_TOTAL_FILES) {
				throw new \InvalidArgumentException(sprintf('Upload exceeds the maximum of %d font files per request.', self::MAX_TOTAL_FILES));
			}

			if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported font file type ".%s" for "%s". Allowed: woff2, ttf, otf, woff, zip.', $ext, $originalName));
			}

			$size = filesize($path);
			if (false === $size || $size <= 0 || $size > self::MAX_FONT_BYTES) {
				throw new \InvalidArgumentException(sprintf('Font file "%s" must be between 1 byte and 10 MiB.', $originalName));
			}

			$bytes = file_get_contents($path);
			if (false === $bytes) {
				throw new \InvalidArgumentException(sprintf('Unable to read uploaded font file "%s".', $originalName));
			}

			$format = $this->detectFormatByMagicBytes($bytes, $originalName);
			if ('woff2' === $format) {
				$this->validateWoff2Header($bytes, $originalName);
			}
			$totalBytes += strlen($bytes);
			if ($totalBytes > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
				throw new \InvalidArgumentException('Total uploaded font payload exceeds the 50 MiB limit.');
			}

			$files[] = new ValidatedFontFile(
				originalFilename: $originalName,
				format: $format,
				bytes: $bytes,
				sha256: hash('sha256', $bytes),
			);
		}

		if ([] === $files) {
			throw new \InvalidArgumentException('No valid font files were found in the upload.');
		}

		if (null !== $this->malwareScanner && $this->malwareScanner->isActive()) {
			foreach ($files as $fontFile) {
				$this->assertCleanBytes($fontFile->originalFilename, $fontFile->bytes, 'font/'.$fontFile->format);
			}
		}

		return $files;
	}

	/**
	 * Validates a raw font binary buffer (used by unit tests and CLI/internal callers).
	 */
	public function validateRawBytes(string $originalFilename, string $bytes): ValidatedFontFile
	{
		$safeName = $this->sanitizeFilename($originalFilename);
		$len = strlen($bytes);
		if ($len <= 0 || $len > self::MAX_FONT_BYTES) {
			throw new \InvalidArgumentException(sprintf('Font file "%s" must be between 1 byte and 10 MiB.', $safeName));
		}

		$format = $this->detectFormatByMagicBytes($bytes, $safeName);
		if ('woff2' === $format) {
			$this->validateWoff2Header($bytes, $safeName);
		}

		if (null !== $this->malwareScanner && $this->malwareScanner->isActive()) {
			$this->assertCleanBytes($safeName, $bytes, 'font/'.$format);
		}

		return new ValidatedFontFile(
			originalFilename: $safeName,
			format: $format,
			bytes: $bytes,
			sha256: hash('sha256', $bytes),
		);
	}

	private function assertCleanBytes(string $filename, string $bytes, string $mimeType): void
	{
		if (null === $this->malwareScanner) {
			return;
		}
		$verdict = $this->malwareScanner->scanBytes(
			$bytes,
			new UploadScanContext('font_upload', $filename, originalFilename: $filename, mimeType: $mimeType, sizeBytes: strlen($bytes), timeoutSeconds: 4),
		);
		if (UploadScanDecision::INFECTED === $verdict->decision) {
			throw new MalwareDetectedException($verdict->threatName ?? 'Malware.Detected', $verdict->severity ?? 'high');
		}
		if (UploadScanDecision::UNAVAILABLE === $verdict->decision) {
			throw new \RuntimeException('File security scanner is temporarily unavailable.');
		}
	}

	public function detectFormatByMagicBytes(string $bytes, string $filename = ''): string
	{
		if (strlen($bytes) < 4) {
			throw new \InvalidArgumentException(sprintf('Font file "%s" is too short to be a valid webfont.', $filename));
		}

		$magic = substr($bytes, 0, 4);

		return match ($magic) {
			'wOF2' => 'woff2',
			'wOFF' => 'woff',
			'OTTO' => 'otf',
			"\x00\x01\x00\x00", 'true', 'typ1' => 'ttf',
			default => throw new \InvalidArgumentException(sprintf('Invalid font magic bytes in "%s". File is not a valid WOFF2, WOFF, TTF, or OTF font.', $filename)),
		};
	}

	/**
	 * Validates the 48-byte WOFF2 header so truncated or polyglot buffers with
	 * a `wOF2` prefix are rejected before storage.
	 */
	private function validateWoff2Header(string $bytes, string $filename): void
	{
		if (strlen($bytes) < 48) {
			throw new \InvalidArgumentException(sprintf('WOFF2 font "%s" has a truncated header.', $filename));
		}
		$hdr = unpack('Nsig/Nflavor/Nlength/nnumTables', $bytes);
		if (false === $hdr || (int) $hdr['length'] !== strlen($bytes) || (int) $hdr['numTables'] <= 0) {
			throw new \InvalidArgumentException(sprintf('WOFF2 font "%s" has an invalid header length or table count.', $filename));
		}
	}

	/**
	 * @return list<ValidatedFontFile>
	 */
	private function extractZip(string $zipPath, string $zipName, int &$runningBytes, int $existingCount = 0): array
	{
		if (!class_exists(\ZipArchive::class)) {
			throw new \InvalidArgumentException('ZIP font pack extraction requires PHP ext-zip.');
		}

		$zip = new \ZipArchive();
		if (true !== $zip->open($zipPath, \ZipArchive::RDONLY)) {
			throw new \InvalidArgumentException(sprintf('Unable to open ZIP archive "%s".', $zipName));
		}

		$extracted = [];
		try {
			$count = $zip->numFiles;
			if ($count > self::MAX_ZIP_FILES * 3) {
				throw new \InvalidArgumentException(sprintf('ZIP archive "%s" contains too many entries.', $zipName));
			}

			for ($i = 0; $i < $count; ++$i) {
				$stat = $zip->statIndex($i);
				if (false === $stat) {
					continue;
				}
				$entryName = $stat['name'];

				// Reject zip-slip traversal, absolute paths, backslashes, and control bytes.
				if (
					'' === $entryName ||
					str_starts_with($entryName, '/') ||
					str_contains($entryName, '\\') ||
					1 === preg_match('/[\x00-\x1f\x7f]/', $entryName)
				) {
					throw new \InvalidArgumentException(sprintf('ZIP archive "%s" contains an unsafe entry path.', $zipName));
				}

				$segments = explode('/', rtrim($entryName, '/'));
				foreach ($segments as $segment) {
					if ('..' === $segment || '.' === $segment) {
						throw new \InvalidArgumentException(sprintf('ZIP archive "%s" contains a path traversal entry.', $zipName));
					}
				}

				// Skip directories, macOS metadata, and hidden dotfiles.
				if (str_ends_with($entryName, '/') || str_starts_with($entryName, '__MACOSX/')) {
					continue;
				}
				$baseName = basename($entryName);
				if ('' === $baseName || str_starts_with($baseName, '.')) {
					continue;
				}

				// Reject symlinks (Unix S_IFLNK = 0120000 in external attributes upper 16 bits).
				$opsys = 0;
				$externalAttr = 0;
				if ($zip->getExternalAttributesIndex($i, $opsys, $externalAttr) && \ZipArchive::OPSYS_UNIX === $opsys) {
					$unixMode = ($externalAttr >> 16) & 0o170000;
					if (0o120000 === $unixMode) {
						throw new \InvalidArgumentException(sprintf('ZIP archive "%s" must not contain symbolic links.', $zipName));
					}
				}

				$ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
				if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
					continue;
				}

				if ((count($extracted) + $existingCount) >= self::MAX_TOTAL_FILES || count($extracted) >= self::MAX_ZIP_FILES) {
					throw new \InvalidArgumentException(sprintf('ZIP archive "%s" exceeds the maximum of %d font files.', $zipName, self::MAX_ZIP_FILES));
				}

				$declaredSize = $stat['size'];
				if ($declaredSize <= 0 || $declaredSize > self::MAX_FONT_BYTES) {
					throw new \InvalidArgumentException(sprintf('Font "%s" in "%s" exceeds the 10 MiB per-file limit.', $baseName, $zipName));
				}
				if (($runningBytes + $declaredSize) > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
					throw new \InvalidArgumentException(sprintf('ZIP archive "%s" exceeds the 50 MiB uncompressed limit.', $zipName));
				}

				$stream = $zip->getStream($entryName);
				if (false === $stream) {
					throw new \InvalidArgumentException(sprintf('Unable to read "%s" from ZIP archive "%s".', $baseName, $zipName));
				}

				$bytes = '';
				try {
					while (!feof($stream)) {
						$chunk = fread($stream, 65536);
						if (false === $chunk) {
							break;
						}
						$bytes .= $chunk;
						if (strlen($bytes) > self::MAX_FONT_BYTES) {
							throw new \InvalidArgumentException(sprintf('Font "%s" in "%s" exceeds the 10 MiB per-file limit.', $baseName, $zipName));
						}
						if (($runningBytes + strlen($bytes)) > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
							throw new \InvalidArgumentException(sprintf('ZIP archive "%s" exceeds the 50 MiB uncompressed limit.', $zipName));
						}
					}
				} finally {
					fclose($stream);
				}

				$runningBytes += strlen($bytes);
				if ($runningBytes > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
					throw new \InvalidArgumentException(sprintf('ZIP archive "%s" exceeds the 50 MiB uncompressed limit.', $zipName));
				}

				$format = $this->detectFormatByMagicBytes($bytes, $baseName);
				if ('woff2' === $format) {
					$this->validateWoff2Header($bytes, $baseName);
				}
				$extracted[] = new ValidatedFontFile(
					originalFilename: $this->sanitizeFilename($baseName),
					format: $format,
					bytes: $bytes,
					sha256: hash('sha256', $bytes),
				);
			}
		} finally {
			$zip->close();
		}

		return $extracted;
	}

	private function sanitizeFilename(string $filename): string
	{
		$base = basename(str_replace('\\', '/', $filename));
		$clean = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $base);

		return '' !== $clean ? substr($clean, 0, 128) : 'font.woff2';
	}
}
