<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\CMS\Storage\AssetStorageInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Wraps `pyftsubset` (fontTools) using explicit argument arrays (never shell
 * strings) to convert TTF/OTF/WOFF uploads to WOFF2, split into standard
 * `unicode-range` slices, and build bounded per-page exact glyph subsets.
 *
 * All stored binaries use content-addressed `{2hex}/{64hex}.woff2` keys
 * matching `LocalAssetStorage::KEY_PATTERN`.
 */
final readonly class Woff2Subsetter
{
	private ?string $pyftsubsetBin;

	public function __construct(
		private AssetStorageInterface $storage,
		?string $pyftsubsetBin = null,
		private ?LoggerInterface $logger = null,
	) {
		$this->pyftsubsetBin = $pyftsubsetBin ?? new ExecutableFinder()->find('pyftsubset');
	}

	public function isAvailable(): bool
	{
		return null !== $this->pyftsubsetBin && '' !== $this->pyftsubsetBin;
	}

	/**
	 * Normalizes an uploaded font to WOFF2 and stores it in `AssetStorageInterface`.
	 *
	 * @return array{sha256:string,token:string,storageKey:string,bytes:int}
	 */
	public function storeNormalizedWoff2(string $bytes, string $sourceFormat): array
	{
		if ('woff2' === $sourceFormat) {
			$woff2Bytes = $bytes;
		} else {
			if (!$this->isAvailable()) {
				throw new \InvalidArgumentException(sprintf('Uploading .%s fonts requires pyftsubset (fonttools) to convert to WOFF2.', $sourceFormat));
			}
			$woff2Bytes = $this->convertToWoff2($bytes, $sourceFormat);
		}

		$sha256 = hash('sha256', $woff2Bytes);
		$token = hash('sha256', 'full:'.$sha256);
		$storageKey = self::storageKeyForToken($token);
		$this->writeWoff2ToStorage($storageKey, $woff2Bytes);

		return [
			'sha256' => $sha256,
			'token' => $token,
			'storageKey' => $storageKey,
			'bytes' => strlen($woff2Bytes),
		];
	}

	/**
	 * Generates standard `unicode-range` WOFF2 slices for a normalized WOFF2 binary.
	 * Skips empty slices and returns an empty list if `pyftsubset` is unavailable.
	 *
	 * @return list<array{name:string,unicodeRange:string,token:string,storageKey:string,bytes:int,glyphCount:int}>
	 */
	public function generateUnicodeRangeSubsets(string $woff2Bytes, string $variantSha256): array
	{
		if (!$this->isAvailable() || null === $this->pyftsubsetBin) {
			return [];
		}

		$tmpDir = sys_get_temp_dir().'/iikiti-font-sub-'.bin2hex(random_bytes(8));
		if (!@mkdir($tmpDir, 0o700, true)) {
			return [];
		}

		$subsets = [];
		try {
			$inPath = $tmpDir.'/source.woff2';
			file_put_contents($inPath, $woff2Bytes);

			foreach (UnicodeRangeCatalog::SLICES as $sliceName => $unicodeRange) {
				$outPath = $tmpDir.'/slice-'.$sliceName.'.woff2';
				$process = new Process([
					$this->pyftsubsetBin,
					$inPath,
					'--unicodes='.$unicodeRange,
					'--flavor=woff2',
					'--layout-features=*',
					'--desubroutinize',
					'--output-file='.$outPath,
				]);
				$process->setTimeout(30);
				$process->run();

				if (!$process->isSuccessful() || !is_file($outPath)) {
					continue;
				}
				$sliceBytes = file_get_contents($outPath);
				if (false === $sliceBytes || strlen($sliceBytes) < 128) {
					continue;
				}

				$sliceToken = hash('sha256', sprintf('subset:%s:%s', $variantSha256, $sliceName));
				$storageKey = self::storageKeyForToken($sliceToken);
				$this->writeWoff2ToStorage($storageKey, $sliceBytes);

				$subsets[] = [
					'name' => $sliceName,
					'unicodeRange' => UnicodeRangeCatalog::formatCssRange($unicodeRange),
					'token' => $sliceToken,
					'storageKey' => $storageKey,
					'bytes' => strlen($sliceBytes),
					'glyphCount' => 0,
				];
			}
		} finally {
			$this->removeTempDir($tmpDir);
		}

		return $subsets;
	}

	/**
	 * Generates an exact per-page glyph WOFF2 subset for the given codepoints.
	 *
	 * @param list<int> $codepoints
	 *
	 * @return array{bytes:int,storageKey:string}|null
	 */
	public function generateExactSubset(string $sourceWoff2Bytes, string $token, array $codepoints): ?array
	{
		if (!$this->isAvailable() || null === $this->pyftsubsetBin) {
			return null;
		}
		if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token) || [] === $codepoints) {
			return null;
		}

		$hexRanges = array_map(static fn (int $cp): string => sprintf('U+%04X', $cp), $codepoints);
		$tmpDir = sys_get_temp_dir().'/iikiti-font-page-'.bin2hex(random_bytes(8));
		if (!@mkdir($tmpDir, 0o700, true)) {
			return null;
		}

		try {
			$inPath = $tmpDir.'/source.woff2';
			$outPath = $tmpDir.'/page.woff2';
			file_put_contents($inPath, $sourceWoff2Bytes);

			$process = new Process([
				$this->pyftsubsetBin,
				$inPath,
				'--unicodes='.implode(',', $hexRanges),
				'--flavor=woff2',
				'--layout-features=*',
				'--desubroutinize',
				'--output-file='.$outPath,
			]);
			$process->setTimeout(30);
			$process->run();

			if (!$process->isSuccessful() || !is_file($outPath)) {
				return null;
			}
			$subsetBytes = file_get_contents($outPath);
			if (false === $subsetBytes || '' === $subsetBytes) {
				return null;
			}

			$storageKey = self::storageKeyForToken($token);
			$this->writeWoff2ToStorage($storageKey, $subsetBytes);

			return [
				'bytes' => strlen($subsetBytes),
				'storageKey' => $storageKey,
			];
		} finally {
			$this->removeTempDir($tmpDir);
		}
	}

	/**
	 * Produces a storage key strictly matching `LocalAssetStorage::KEY_PATTERN`.
	 */
	public static function storageKeyForToken(string $token): string
	{
		if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token)) {
			throw new \InvalidArgumentException('Invalid font token for storage key.');
		}

		return substr($token, 0, 2).'/'.$token.'.woff2';
	}

	private function convertToWoff2(string $bytes, string $sourceFormat): string
	{
		if (null === $this->pyftsubsetBin) {
			throw new \RuntimeException('pyftsubset is not available.');
		}

		if (!in_array($sourceFormat, ['ttf', 'otf', 'woff'], true)) {
			throw new \InvalidArgumentException('Unsupported font conversion format.');
		}

		$tmpDir = sys_get_temp_dir().'/iikiti-font-conv-'.bin2hex(random_bytes(8));
		if (!@mkdir($tmpDir, 0o700, true)) {
			throw new \RuntimeException('Unable to create temporary font conversion directory.');
		}

		try {
			$inPath = $tmpDir.'/source.'.$sourceFormat;
			$outPath = $tmpDir.'/out.woff2';
			file_put_contents($inPath, $bytes);

			$process = new Process([
				$this->pyftsubsetBin,
				$inPath,
				'*',
				'--flavor=woff2',
				'--layout-features=*',
				'--output-file='.$outPath,
			]);
			$process->setTimeout(30);
			$process->run();

			if (!$process->isSuccessful() || !is_file($outPath)) {
				$this->logger?->warning('pyftsubset WOFF2 conversion failed.', [
					'format' => $sourceFormat,
					'stderr' => substr(trim($process->getErrorOutput()), 0, 512),
				]);

				throw new \InvalidArgumentException(sprintf('Failed to convert .%s font to WOFF2.', $sourceFormat));
			}

			$woff2 = file_get_contents($outPath);
			if (false === $woff2 || 'wOF2' !== substr($woff2, 0, 4)) {
				throw new \InvalidArgumentException('Converted font output is not a valid WOFF2 binary.');
			}

			return $woff2;
		} finally {
			$this->removeTempDir($tmpDir);
		}
	}

	private function writeWoff2ToStorage(string $storageKey, string $bytes): void
	{
		$stream = fopen('php://temp', 'w+b');
		if (false === $stream) {
			throw new \RuntimeException('Unable to open memory stream for font storage.');
		}
		try {
			fwrite($stream, $bytes);
			rewind($stream);
			$this->storage->writeStream($storageKey, $stream, 'font/woff2');
		} finally {
			fclose($stream);
		}
	}

	private function removeTempDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$entries = scandir($dir);
		foreach (false !== $entries ? $entries : [] as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}
			@unlink($dir.'/'.$entry);
		}
		@rmdir($dir);
	}
}
