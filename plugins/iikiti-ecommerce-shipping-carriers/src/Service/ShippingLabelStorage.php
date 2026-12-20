<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

/**
 * Private local filesystem storage for shipping label PDFs/ZPLs/PNGs.
 * Enforces magic-byte validation, 10 MB size cap, path traversal containment,
 * and SHA-256 integrity verification on read.
 */
final readonly class ShippingLabelStorage
{
	public const MAX_BYTES = 10_485_760;

	public function __construct(
		private string $baseDir,
	) {
	}

	/**
	 * @return array{storagePath: string, sha256: string, sizeBytes: int, format: string}
	 */
	public function store(int $siteId, string $format, string $bytes): array
	{
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('A valid siteId is required.');
		}
		$normFormat = strtolower(trim($format));
		if (!in_array($normFormat, ['pdf', 'zpl', 'png'], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported label format "%s".', $format));
		}
		$size = strlen($bytes);
		if (0 === $size || $size > self::MAX_BYTES) {
			throw new \InvalidArgumentException('Label file size must be between 1 byte and 10 MB.');
		}
		$this->assertMagicBytes($normFormat, $bytes);

		$now = new \DateTimeImmutable();
		$relativeDir = sprintf('%d/%s/%s', $siteId, $now->format('Y'), $now->format('m'));
		$targetDir = rtrim($this->baseDir, '/').'/'.$relativeDir;
		if (!is_dir($targetDir) && !mkdir($targetDir, 0o750, true) && !is_dir($targetDir)) {
			throw new \RuntimeException('Unable to create shipping label storage directory.');
		}

		$filename = bin2hex(random_bytes(16)).'.'.$normFormat;
		$relativePath = $relativeDir.'/'.$filename;
		$fullPath = $targetDir.'/'.$filename;

		if (false === file_put_contents($fullPath, $bytes, LOCK_EX)) {
			throw new \RuntimeException('Failed to write shipping label file.');
		}
		@chmod($fullPath, 0o640);

		return [
			'storagePath' => $relativePath,
			'sha256' => hash('sha256', $bytes),
			'sizeBytes' => $size,
			'format' => $normFormat,
		];
	}

	public function read(string $relativePath, ?string $expectedSha256 = null): string
	{
		$fullPath = $this->resolveContainedPath($relativePath);
		if (!is_file($fullPath)) {
			throw new \RuntimeException('Shipping label file not found.');
		}
		$bytes = file_get_contents($fullPath);
		if (false === $bytes) {
			throw new \RuntimeException('Unable to read shipping label file.');
		}
		if (null !== $expectedSha256 && '' !== $expectedSha256) {
			if (!hash_equals($expectedSha256, hash('sha256', $bytes))) {
				throw new \RuntimeException('Shipping label integrity check failed.');
			}
		}

		return $bytes;
	}

	public function delete(string $relativePath): bool
	{
		try {
			$fullPath = $this->resolveContainedPath($relativePath);
		} catch (\Throwable) {
			return false;
		}
		if (!is_file($fullPath)) {
			return false;
		}

		return unlink($fullPath);
	}

	public static function contentTypeForFormat(string $format): string
	{
		return match (strtolower(trim($format))) {
			'pdf' => 'application/pdf',
			'png' => 'image/png',
			'zpl' => 'application/x-zpl',
			default => 'application/octet-stream',
		};
	}

	private function assertMagicBytes(string $format, string $bytes): void
	{
		if ('pdf' === $format && !str_starts_with($bytes, '%PDF-')) {
			throw new \InvalidArgumentException('Invalid PDF label payload.');
		}
		if ('png' === $format && !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
			throw new \InvalidArgumentException('Invalid PNG label payload.');
		}
		if ('zpl' === $format && (str_contains($bytes, "\0") || !str_starts_with(ltrim($bytes), '^XA'))) {
			throw new \InvalidArgumentException('Invalid ZPL label payload.');
		}
	}

	private function resolveContainedPath(string $relativePath): string
	{
		if ('' === trim($relativePath) || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) {
			throw new \InvalidArgumentException('Invalid label storage path.');
		}
		$realBase = realpath($this->baseDir);
		if (false === $realBase) {
			throw new \RuntimeException('Label storage directory does not exist.');
		}
		$fullPath = realpath($realBase.'/'.$relativePath);
		if (false === $fullPath || !str_starts_with($fullPath, $realBase.DIRECTORY_SEPARATOR)) {
			throw new \InvalidArgumentException('Label path escapes storage root.');
		}

		return $fullPath;
	}
}
