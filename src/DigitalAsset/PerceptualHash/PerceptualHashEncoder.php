<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\PerceptualHash;

use iikiti\CMS\Service\BlurHashEncoder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Pure-PHP perceptual image hashing engine computing 64-bit dHash (difference hash)
 * and 64-bit DCT-II pHash digests with zero external PHP library dependencies.
 *
 * Uses GD when available (with EXIF orientation handling and dimension bomb checks)
 * and falls back to ImageMagick (`magick`) to decode formats GD may lack (e.g. AVIF).
 */
final class PerceptualHashEncoder
{
	private const DHASH_WIDTH = 9;
	private const DHASH_HEIGHT = 8;
	private const PHASH_SIZE = 32;
	private const PHASH_DCT_SIZE = 8;

	/** @var list<list<float>>|null */
	private static ?array $cosineTable = null;

	public function __construct(
		private readonly Filesystem $filesystem = new Filesystem(),
	) {
	}

	/**
	 * Computes both 64-bit dHash and pHash digests from an image file on disk.
	 * Returns null when the file cannot be decoded or exceeds safe dimension limits.
	 */
	public function encodeFromFile(string $path): ?PerceptualHashResult
	{
		if (!is_file($path) || !is_readable($path)) {
			return null;
		}

		$dimensions = @getimagesize($path);
		if (
			is_array($dimensions) && (
				$dimensions[0] < 1 ||
				$dimensions[1] < 1 ||
				$dimensions[0] > BlurHashEncoder::MAX_DIMENSION ||
				$dimensions[1] > BlurHashEncoder::MAX_DIMENSION ||
				($dimensions[0] * $dimensions[1]) > BlurHashEncoder::MAX_PIXELS
			)
		) {
			return null;
		}

		$loaded = $this->loadGdImage($path);
		if (null === $loaded) {
			return null;
		}
		[$image, $alreadyAutoOriented] = $loaded;

		if (!$alreadyAutoOriented) {
			$image = $this->applyExifOrientation($image, $path);
		}
		$dhash = $this->computeDhashFromGd($image);
		$phash = $this->computePhashFromGd($image);

		return new PerceptualHashResult($dhash, $phash);
	}

	/**
	 * Computes a 64-bit dHash (16 lowercase hex chars) from a 9x8 grayscale luminance grid.
	 *
	 * @param list<list<float>> $grid Rows indexed `[0..7][0..8]`
	 */
	public static function computeDhashFromLuminanceGrid(array $grid): string
	{
		$hex = '';
		$nibble = 0;
		$bitCount = 0;

		for ($y = 0; $y < self::DHASH_HEIGHT; ++$y) {
			for ($x = 0; $x < self::DHASH_HEIGHT; ++$x) {
				$bit = $grid[$y][$x] > $grid[$y][$x + 1] ? 1 : 0;
				$nibble = ($nibble << 1) | $bit;
				++$bitCount;
				if (4 === $bitCount) {
					$hex .= dechex($nibble);
					$nibble = 0;
					$bitCount = 0;
				}
			}
		}

		return $hex;
	}

	/**
	 * Computes a 64-bit DCT-II pHash (16 lowercase hex chars) from a 32x32 grayscale luminance grid.
	 *
	 * @param list<list<float>> $grid Rows indexed `[0..31][0..31]`
	 */
	public static function computePhashFromLuminanceGrid(array $grid): string
	{
		$cos = self::getCosineTable();
		$n = self::PHASH_SIZE;
		$k = self::PHASH_DCT_SIZE;

		// Separable 2D DCT-II: first transform rows, then transform columns for top-left 8x8.
		$rowTransformed = array_fill(0, $n, array_fill(0, $k, 0.0));
		for ($y = 0; $y < $n; ++$y) {
			$row = $grid[$y];
			for ($u = 0; $u < $k; ++$u) {
				$sum = 0.0;
				$cosU = $cos[$u];
				for ($x = 0; $x < $n; ++$x) {
					$sum += $row[$x] * $cosU[$x];
				}
				$rowTransformed[$y][$u] = $sum;
			}
		}

		$coeffs = [];
		$acCoeffs = [];
		for ($v = 0; $v < $k; ++$v) {
			$cosV = $cos[$v];
			for ($u = 0; $u < $k; ++$u) {
				$sum = 0.0;
				for ($y = 0; $y < $n; ++$y) {
					$sum += $rowTransformed[$y][$u] * $cosV[$y];
				}
				$coeffs[] = $sum;
				if (!(0 === $u && 0 === $v)) {
					$acCoeffs[] = $sum;
				}
			}
		}

		sort($acCoeffs);
		// 63 AC coefficients -> median is exact middle element at index 31.
		$median = $acCoeffs[31];

		$hex = '';
		$nibble = 0;
		$bitCount = 0;
		foreach ($coeffs as $value) {
			$bit = $value > $median ? 1 : 0;
			$nibble = ($nibble << 1) | $bit;
			++$bitCount;
			if (4 === $bitCount) {
				$hex .= dechex($nibble);
				$nibble = 0;
				$bitCount = 0;
			}
		}

		return $hex;
	}

	/**
	 * Computes exact Hamming distance (0..64) between two 16-char hexadecimal perceptual hashes.
	 */
	public static function hammingDistance(string $hexA, string $hexB): int
	{
		$a = strtolower(trim($hexA));
		$b = strtolower(trim($hexB));
		if (!self::isValidHexHash($a) || !self::isValidHexHash($b)) {
			throw new \InvalidArgumentException('Perceptual hashes must be 16-character hexadecimal strings.');
		}

		$popcountTable = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];
		$distance = 0;
		for ($i = 0; $i < 16; ++$i) {
			$nibbleA = (int) hexdec($a[$i]);
			$nibbleB = (int) hexdec($b[$i]);
			$distance += $popcountTable[$nibbleA ^ $nibbleB];
		}

		return $distance;
	}

	/**
	 * Converts dHash and pHash Hamming distances into a normalized similarity score in [0.0, 1.0].
	 */
	public static function similarityScore(?int $dhashDistance, ?int $phashDistance): float
	{
		$distances = array_filter([$dhashDistance, $phashDistance], static fn (?int $d): bool => null !== $d);
		if ([] === $distances) {
			return 0.0;
		}
		$minDistance = max(0, min(64, min($distances)));

		return round(1.0 - ($minDistance / 64.0), 4);
	}

	public static function isValidHexHash(string $value): bool
	{
		return 1 === preg_match('/^[a-f0-9]{16}$/', strtolower(trim($value)));
	}

	/**
	 * Converts RGB (0..255) to perceptual grayscale luminance using ITU-R BT.601 weights.
	 */
	public static function rgbToLuminance(int $r, int $g, int $b): float
	{
		return (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
	}

	/**
	 * @return list<list<float>>
	 */
	private static function getCosineTable(): array
	{
		if (null !== self::$cosineTable) {
			return self::$cosineTable;
		}

		$table = [];
		$n = self::PHASH_SIZE;
		for ($k = 0; $k < self::PHASH_DCT_SIZE; ++$k) {
			$row = [];
			for ($i = 0; $i < $n; ++$i) {
				$row[] = cos((M_PI * (2 * $i + 1) * $k) / (2 * $n));
			}
			$table[] = $row;
		}
		self::$cosineTable = $table;

		return $table;
	}

	private function computeDhashFromGd(\GdImage $source): string
	{
		$grid = $this->sampleLuminanceGrid($source, self::DHASH_WIDTH, self::DHASH_HEIGHT);

		return self::computeDhashFromLuminanceGrid($grid);
	}

	private function computePhashFromGd(\GdImage $source): string
	{
		$grid = $this->sampleLuminanceGrid($source, self::PHASH_SIZE, self::PHASH_SIZE);

		return self::computePhashFromLuminanceGrid($grid);
	}

	/**
	 * @param int<1, max> $targetW
	 * @param int<1, max> $targetH
	 *
	 * @return list<list<float>>
	 */
	private function sampleLuminanceGrid(\GdImage $source, int $targetW, int $targetH): array
	{
		$canvas = imagecreatetruecolor($targetW, $targetH);
		if (false === $canvas) {
			throw new \RuntimeException('Failed to allocate GD canvas for perceptual hashing.');
		}

		$white = imagecolorallocate($canvas, 255, 255, 255);
		if (false !== $white) {
			imagefilledrectangle($canvas, 0, 0, $targetW - 1, $targetH - 1, $white);
		}
		imagealphablending($canvas, true);
		imagecopyresampled(
			$canvas,
			$source,
			0,
			0,
			0,
			0,
			$targetW,
			$targetH,
			imagesx($source),
			imagesy($source),
		);

		$grid = [];
		for ($y = 0; $y < $targetH; ++$y) {
			$row = [];
			for ($x = 0; $x < $targetW; ++$x) {
				$rgb = imagecolorat($canvas, $x, $y);
				if (false === $rgb) {
					$row[] = 0.0;
					continue;
				}
				$r = ($rgb >> 16) & 0xFF;
				$g = ($rgb >> 8) & 0xFF;
				$b = $rgb & 0xFF;
				$row[] = self::rgbToLuminance($r, $g, $b);
			}
			$grid[] = $row;
		}

		return $grid;
	}

	/**
	 * @return array{0: \GdImage, 1: bool}|null `[image, alreadyAutoOriented]`
	 */
	private function loadGdImage(string $path): ?array
	{
		if (function_exists('imagecreatefromstring')) {
			$bytes = @file_get_contents($path);
			if (is_string($bytes) && '' !== $bytes) {
				$decoded = @imagecreatefromstring($bytes);
				if ($decoded instanceof \GdImage) {
					return [$decoded, false];
				}
			}
		}

		// Fallback via ImageMagick for formats GD cannot decode (e.g., AVIF).
		// Keep tempnam() file intact (no unlink TOCTOU) and pass explicit PNG24: coder prefix.
		$pngPath = tempnam(sys_get_temp_dir(), 'iikiti_phash_');
		if (false === $pngPath) {
			return null;
		}

		try {
			$process = new Process([
				'magick',
				'-limit', 'memory', '256MiB',
				'-limit', 'map', '512MiB',
				'-limit', 'disk', '1GiB',
				'-limit', 'area', '100MP',
				'-limit', 'time', '15',
				$path.'[0]',
				'-auto-orient',
				'-resize',
				'64x64!',
				'PNG24:'.$pngPath,
			]);
			$process->setTimeout(15)->run();
			if (!$process->isSuccessful() || !is_file($pngPath)) {
				return null;
			}

			$bytes = @file_get_contents($pngPath);
			if (!is_string($bytes) || '' === $bytes) {
				return null;
			}
			$decoded = @imagecreatefromstring($bytes);

			return $decoded instanceof \GdImage ? [$decoded, true] : null;
		} catch (\Throwable) {
			return null;
		} finally {
			$this->filesystem->remove($pngPath);
		}
	}

	private function applyExifOrientation(\GdImage $image, string $path): \GdImage
	{
		if (!function_exists('exif_read_data')) {
			return $image;
		}

		$exif = @exif_read_data($path);
		if (!is_array($exif)) {
			return $image;
		}

		$orientation = isset($exif['Orientation']) && (is_int($exif['Orientation']) || (is_string($exif['Orientation']) && ctype_digit($exif['Orientation']))) ?
			(int) $exif['Orientation'] :
			1;

		switch ($orientation) {
			case 2:
				imageflip($image, IMG_FLIP_HORIZONTAL);

				return $image;
			case 3:
				$rotated = imagerotate($image, 180, 0);

				return $rotated instanceof \GdImage ? $rotated : $image;
			case 4:
				imageflip($image, IMG_FLIP_VERTICAL);

				return $image;
			case 5:
				imageflip($image, IMG_FLIP_HORIZONTAL);
				$rotated = imagerotate($image, -90, 0);

				return $rotated instanceof \GdImage ? $rotated : $image;
			case 6:
				$rotated = imagerotate($image, -90, 0);

				return $rotated instanceof \GdImage ? $rotated : $image;
			case 7:
				imageflip($image, IMG_FLIP_HORIZONTAL);
				$rotated = imagerotate($image, 90, 0);

				return $rotated instanceof \GdImage ? $rotated : $image;
			case 8:
				$rotated = imagerotate($image, 90, 0);

				return $rotated instanceof \GdImage ? $rotated : $image;
			default:
				return $image;
		}
	}
}
