<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\ImageEdit;

use iikiti\CMS\Service\ImageThumbnailProcessor;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Server-authoritative ImageMagick renderer for non-destructive {@see ImageEditRecipe}s.
 *
 * Uses strict argument arrays (zero shell interpolation), enforces dimension bomb limits
 * and ImageMagick resource limits, preserves embedded ICC profiles while stripping
 * EXIF/GPS/IPTC/XMP/comment metadata, permanently bakes redactions into pixels, and
 * escapes text watermarks against ImageMagick `%`/`@` expansion.
 */
final class ImageEditRenderer
{
	public const MAX_SOURCE_DIMENSION = 20000;
	public const MAX_SOURCE_PIXELS = 100_000_000;
	public const MAX_OUTPUT_DIMENSION = 4096;
	public const MAX_BLUR_SIGMA = 40.0;
	private const PROCESS_TIMEOUT_SECONDS = 30;

	/** @var list<string> */
	public const ALLOWED_RASTER_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'image/avif',
	];

	/** @var array<string, string> */
	private const FORMAT_TO_MIME = [
		'jpg' => 'image/jpeg',
		'png' => 'image/png',
		'gif' => 'image/gif',
		'webp' => 'image/webp',
		'avif' => 'image/avif',
	];

	/** @var array<string, string> */
	private const MIME_TO_FORMAT = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/gif' => 'gif',
		'image/webp' => 'webp',
		'image/avif' => 'avif',
	];

	/** @var array<string, string> */
	private const POSITION_TO_GRAVITY = [
		'top-left' => 'NorthWest',
		'top-center' => 'North',
		'top-right' => 'NorthEast',
		'center-left' => 'West',
		'center' => 'Center',
		'center-right' => 'East',
		'bottom-left' => 'SouthWest',
		'bottom-center' => 'South',
		'bottom-right' => 'SouthEast',
		'tile' => 'NorthWest',
	];

	/** @var list<string>|null */
	private ?array $supportedFormats = null;

	/**
	 * @param (\Closure(): list<string>)|null     $formatDetector
	 * @param (\Closure(list<string>): void)|null $commandRunner
	 */
	public function __construct(
		private readonly Filesystem $filesystem = new Filesystem(),
		private readonly ?\Closure $formatDetector = null,
		private readonly ?\Closure $commandRunner = null,
	) {
	}

	/**
	 * Escapes user-supplied watermark text so ImageMagick never interprets `%` format
	 * escapes or `@filename` file-read expansion.
	 */
	public static function escapeWatermarkText(string $text): string
	{
		$cleaned = str_replace('%', '%%', $text);
		if (str_starts_with($cleaned, '@')) {
			$cleaned = ' '.$cleaned;
		}

		return $cleaned;
	}

	/**
	 * Computes deterministic output dimensions after rotation, crop, and resize cap.
	 *
	 * @return array{width: int, height: int, cropX: int, cropY: int, cropW: int, cropH: int}
	 */
	public static function computeGeometry(int $srcW, int $srcH, ImageEditRecipe $recipe): array
	{
		$rotW = in_array($recipe->rotate, [90, 270], true) ? $srcH : $srcW;
		$rotH = in_array($recipe->rotate, [90, 270], true) ? $srcW : $srcH;

		$crop = $recipe->crop;
		if (null !== $crop) {
			$cropX = max(0, min($rotW - 1, (int) round($crop['x'] * $rotW)));
			$cropY = max(0, min($rotH - 1, (int) round($crop['y'] * $rotH)));
			$cropW = max(1, min($rotW - $cropX, (int) round($crop['width'] * $rotW)));
			$cropH = max(1, min($rotH - $cropY, (int) round($crop['height'] * $rotH)));
		} else {
			$cropX = 0;
			$cropY = 0;
			$cropW = $rotW;
			$cropH = $rotH;
		}

		$outW = $cropW;
		$outH = $cropH;

		$capW = min(self::MAX_OUTPUT_DIMENSION, $recipe->output['maxWidth'] ?? self::MAX_OUTPUT_DIMENSION);
		$capH = min(self::MAX_OUTPUT_DIMENSION, $recipe->output['maxHeight'] ?? self::MAX_OUTPUT_DIMENSION);

		if ($outW > $capW || $outH > $capH) {
			$scale = min($capW / $outW, $capH / $outH);
			$outW = max(1, (int) round($outW * $scale));
			$outH = max(1, (int) round($outH * $scale));
		}

		return [
			'width' => $outW,
			'height' => $outH,
			'cropX' => $cropX,
			'cropY' => $cropY,
			'cropW' => $cropW,
			'cropH' => $cropH,
		];
	}

	/**
	 * Builds the ordered ImageMagick `magick` argument array for a recipe.
	 *
	 * @return list<string>
	 */
	public function buildCommand(
		string $sourcePath,
		string $outputPath,
		int $srcW,
		int $srcH,
		string $targetFormat,
		ImageEditRecipe $recipe,
		?string $watermarkImagePath = null,
	): array {
		$geom = self::computeGeometry($srcW, $srcH, $recipe);
		$outW = $geom['width'];
		$outH = $geom['height'];

		$cmd = [
			'magick',
			'-limit', 'memory', '256MiB',
			'-limit', 'map', '512MiB',
			'-limit', 'disk', '1GiB',
			'-limit', 'area', '100MP',
			'-limit', 'time', '25',
			$sourcePath.'[0]',
			'-auto-orient',
			'+profile', '!icc,*',
			'+set', 'comment',
		];

		if (0 !== $recipe->rotate) {
			$cmd[] = '-rotate';
			$cmd[] = (string) $recipe->rotate;
		}
		if ($recipe->flipH) {
			$cmd[] = '-flop';
		}
		if ($recipe->flipV) {
			$cmd[] = '-flip';
		}

		if (null !== $recipe->crop) {
			$cmd[] = '-crop';
			$cmd[] = sprintf('%dx%d+%d+%d', $geom['cropW'], $geom['cropH'], $geom['cropX'], $geom['cropY']);
			$cmd[] = '+repage';
		}

		if ($outW !== $geom['cropW'] || $outH !== $geom['cropH']) {
			$cmd[] = '-resize';
			$cmd[] = sprintf('%dx%d>', $outW, $outH);
			$cmd[] = '+repage';
		}

		// Apply redactions permanently in post-crop, post-resize coordinates.
		foreach ($recipe->redactions as $redaction) {
			$rx = max(0, min($outW - 1, (int) round($redaction['x'] * $outW)));
			$ry = max(0, min($outH - 1, (int) round($redaction['y'] * $outH)));
			$rw = max(1, min($outW - $rx, (int) round($redaction['width'] * $outW)));
			$rh = max(1, min($outH - $ry, (int) round($redaction['height'] * $outH)));

			if ('solid' === $redaction['mode']) {
				$cmd[] = '-fill';
				$cmd[] = $redaction['color'];
				$cmd[] = '-draw';
				$cmd[] = sprintf('rectangle %d,%d %d,%d', $rx, $ry, $rx + $rw - 1, $ry + $rh - 1);
			} elseif ('blur' === $redaction['mode']) {
				$sigma = min(
					self::MAX_BLUR_SIGMA,
					max(2.0, round(($redaction['strength'] / 100.0) * max(12.0, min($rw, $rh) * 0.25), 2)),
				);
				$cmd[] = '(';
				$cmd[] = '+clone';
				$cmd[] = '-crop';
				$cmd[] = sprintf('%dx%d+%d+%d', $rw, $rh, $rx, $ry);
				$cmd[] = '+repage';
				$cmd[] = '-blur';
				$cmd[] = sprintf('0x%.2f', $sigma);
				$cmd[] = ')';
				$cmd[] = '-geometry';
				$cmd[] = sprintf('+%d+%d', $rx, $ry);
				$cmd[] = '-compose';
				$cmd[] = 'Over';
				$cmd[] = '-composite';
			} else {
				// Pixelate: shrink with Point filter then scale back up to exact region size.
				$blockSize = max(2, (int) round(2 + ($redaction['strength'] / 100.0) * max(6.0, min($rw, $rh) * 0.15)));
				$tinyW = max(1, (int) round($rw / $blockSize));
				$tinyH = max(1, (int) round($rh / $blockSize));
				$cmd[] = '(';
				$cmd[] = '+clone';
				$cmd[] = '-crop';
				$cmd[] = sprintf('%dx%d+%d+%d', $rw, $rh, $rx, $ry);
				$cmd[] = '+repage';
				$cmd[] = '-filter';
				$cmd[] = 'Point';
				$cmd[] = '-resize';
				$cmd[] = sprintf('%dx%d!', $tinyW, $tinyH);
				$cmd[] = '-resize';
				$cmd[] = sprintf('%dx%d!', $rw, $rh);
				$cmd[] = ')';
				$cmd[] = '-geometry';
				$cmd[] = sprintf('+%d+%d', $rx, $ry);
				$cmd[] = '-compose';
				$cmd[] = 'Over';
				$cmd[] = '-composite';
			}
		}

		// Apply watermark overlay onto the already-redacted $cmd pipeline.
		$watermark = $recipe->watermark;
		if (null !== $watermark) {
			$opacity = $watermark['opacity'];
			$position = $watermark['position'];
			$scale = $watermark['scale'];
			$marginPx = (int) round($watermark['margin'] * min($outW, $outH));
			$gravity = self::POSITION_TO_GRAVITY[$position] ?? 'SouthEast';

			if ('text' === $watermark['type'] && isset($watermark['text'])) {
				$safeText = self::escapeWatermarkText($watermark['text']);
				$hexColor = $watermark['color'] ?? '#ffffff';
				$rgbaColor = self::hexToRgbaString($hexColor, $opacity);
				$pointSize = max(10, (int) round($outW * $scale * 0.18));

				if ('tile' === $position) {
					$stepX = max($pointSize * 4, (int) round($outW / 3));
					$stepY = max($pointSize * 3, (int) round($outH / 3));
					$cmd[] = '-fill';
					$cmd[] = $rgbaColor;
					$cmd[] = '-pointsize';
					$cmd[] = (string) $pointSize;
					$cmd[] = '-gravity';
					$cmd[] = 'NorthWest';
					for ($ty = (int) round($stepY / 2); $ty < $outH; $ty += $stepY) {
						for ($tx = (int) round($stepX / 3); $tx < $outW; $tx += $stepX) {
							$cmd[] = '-annotate';
							$cmd[] = sprintf('-25x-25+%d+%d', $tx, $ty);
							$cmd[] = $safeText;
						}
					}
				} else {
					$cmd[] = '-fill';
					$cmd[] = $rgbaColor;
					$cmd[] = '-pointsize';
					$cmd[] = (string) $pointSize;
					$cmd[] = '-gravity';
					$cmd[] = $gravity;
					$cmd[] = '-annotate';
					$cmd[] = sprintf('+%d+%d', $marginPx, $marginPx);
					$cmd[] = $safeText;
				}
			} elseif ('image' === $watermark['type'] && null !== $watermarkImagePath) {
				$wmW = max(16, (int) round($outW * $scale));
				$opacityFactor = max(0.05, min(1.0, $opacity));

				if ('tile' === $position) {
					// Append mpr:wm_tile stages directly onto $cmd so all prior redactions are preserved.
					$this->appendTiledImageWatermarkStages($cmd, $watermarkImagePath, $wmW, $opacityFactor, $outW, $outH);
				} else {
					$cmd[] = '(';
					$cmd[] = $watermarkImagePath.'[0]';
					$cmd[] = '-auto-orient';
					$cmd[] = '-alpha';
					$cmd[] = 'set';
					$cmd[] = '-resize';
					$cmd[] = sprintf('%dx%d>', $wmW, $wmW);
					$cmd[] = '-channel';
					$cmd[] = 'A';
					$cmd[] = '-evaluate';
					$cmd[] = 'multiply';
					$cmd[] = sprintf('%.3f', $opacityFactor);
					$cmd[] = '+channel';
					$cmd[] = ')';
					$cmd[] = '-gravity';
					$cmd[] = $gravity;
					$cmd[] = '-geometry';
					$cmd[] = sprintf('+%d+%d', $marginPx, $marginPx);
					$cmd[] = '-compose';
					$cmd[] = 'Over';
					$cmd[] = '-composite';
				}
			}
		}

		if (in_array($targetFormat, ['jpg', 'webp', 'avif'], true)) {
			$cmd[] = '-quality';
			$cmd[] = (string) $recipe->output['quality'];
		}

		$cmd[] = $outputPath;

		return $cmd;
	}

	/**
	 * Renders a recipe from a local source image path into a newly created temp file.
	 * Caller is responsible for deleting `$result['path']`.
	 *
	 * @return array{
	 *     path: string,
	 *     mimeType: string,
	 *     format: string,
	 *     quality: ?int,
	 *     width: int,
	 *     height: int,
	 *     size: int,
	 *     checksum: string,
	 * }
	 */
	public function render(
		string $sourcePath,
		string $sourceMimeType,
		ImageEditRecipe $recipe,
		?string $watermarkImagePath = null,
	): array {
		$normalizedSourceMime = strtolower(trim($sourceMimeType));
		if (!in_array($normalizedSourceMime, self::ALLOWED_RASTER_MIME_TYPES, true)) {
			throw new \InvalidArgumentException('Unsupported source image MIME type.');
		}

		$dimensions = @getimagesize($sourcePath);
		if (
			false === $dimensions ||
			$dimensions[0] < 1 ||
			$dimensions[1] < 1 ||
			$dimensions[0] > self::MAX_SOURCE_DIMENSION ||
			$dimensions[1] > self::MAX_SOURCE_DIMENSION ||
			($dimensions[0] * $dimensions[1]) > self::MAX_SOURCE_PIXELS
		) {
			throw new \RuntimeException('Source image dimensions are invalid or exceed processing limits.');
		}

		if (null !== $watermarkImagePath) {
			$wmDims = @getimagesize($watermarkImagePath);
			if (
				false === $wmDims ||
				$wmDims[0] < 1 ||
				$wmDims[1] < 1 ||
				$wmDims[0] > self::MAX_SOURCE_DIMENSION ||
				$wmDims[1] > self::MAX_SOURCE_DIMENSION ||
				($wmDims[0] * $wmDims[1]) > self::MAX_SOURCE_PIXELS
			) {
				throw new \InvalidArgumentException('Watermark image dimensions are invalid or exceed processing limits.');
			}
		}

		$srcW = $dimensions[0];
		$srcH = $dimensions[1];
		if (function_exists('exif_read_data')) {
			$exif = @exif_read_data($sourcePath);
			if (is_array($exif) && in_array((int) ($exif['Orientation'] ?? 1), [5, 6, 7, 8], true)) {
				[$srcW, $srcH] = [$srcH, $srcW];
			}
		}

		$targetFormat = $this->resolveTargetFormat($normalizedSourceMime, $recipe->output['format']);
		$targetMime = self::FORMAT_TO_MIME[$targetFormat] ?? 'image/jpeg';

		$supported = $this->getSupportedFormats();
		if ([] !== $supported && !in_array($targetFormat, $supported, true)) {
			throw new \InvalidArgumentException(sprintf('ImageMagick on this host does not support writing "%s" images.', $targetFormat));
		}

		// Keep tempnam() file intact (no unlink TOCTOU) and pass explicit coder prefix to ImageMagick.
		$outputPath = tempnam(sys_get_temp_dir(), 'iikiti_edit_');
		if (false === $outputPath) {
			throw new \RuntimeException('Unable to allocate temporary file for image rendering.');
		}
		$coderPrefix = strtoupper($targetFormat);
		$outputSpec = ('JPG' === $coderPrefix ? 'JPEG' : $coderPrefix).':'.$outputPath;

		try {
			$command = $this->buildCommand($sourcePath, $outputSpec, $srcW, $srcH, $targetFormat, $recipe, $watermarkImagePath);
			$this->runCommand($command);

			if (!is_file($outputPath)) {
				throw new \RuntimeException('Image rendering did not produce an output file.');
			}

			$rawSize = filesize($outputPath);
			if (false === $rawSize || $rawSize < 1) {
				throw new \RuntimeException('Image rendering produced an empty output file.');
			}

			$outDims = @getimagesize($outputPath);
			if (false !== $outDims && $outDims[0] > 0 && $outDims[1] > 0) {
				$outW = $outDims[0];
				$outH = $outDims[1];
			} else {
				$geom = self::computeGeometry($srcW, $srcH, $recipe);
				$outW = $geom['width'];
				$outH = $geom['height'];
			}

			$checksum = hash_file('sha256', $outputPath);
			if (!is_string($checksum)) {
				throw new \RuntimeException('Failed to compute SHA-256 checksum for rendered image.');
			}

			return [
				'path' => $outputPath,
				'mimeType' => $targetMime,
				'format' => $targetFormat,
				'quality' => in_array($targetFormat, ['jpg', 'webp', 'avif'], true) ? $recipe->output['quality'] : null,
				'width' => $outW,
				'height' => $outH,
				'size' => $rawSize,
				'checksum' => strtolower($checksum),
			];
		} catch (\Throwable $exception) {
			$this->filesystem->remove($outputPath);
			throw $exception;
		}
	}

	/**
	 * @param list<string> $cmd
	 */
	private function appendTiledImageWatermarkStages(
		array &$cmd,
		string $watermarkImagePath,
		int $wmW,
		float $opacity,
		int $outW,
		int $outH,
	): void {
		$cmd[] = '(';
		$cmd[] = $watermarkImagePath.'[0]';
		$cmd[] = '-auto-orient';
		$cmd[] = '-alpha';
		$cmd[] = 'set';
		$cmd[] = '-resize';
		$cmd[] = sprintf('%dx%d>', $wmW, $wmW);
		$cmd[] = '-background';
		$cmd[] = 'none';
		$cmd[] = '-gravity';
		$cmd[] = 'Center';
		$cmd[] = '-extent';
		$cmd[] = sprintf('%dx%d', max($wmW + 32, (int) round($outW / 3)), max($wmW + 32, (int) round($outH / 3)));
		$cmd[] = '-channel';
		$cmd[] = 'A';
		$cmd[] = '-evaluate';
		$cmd[] = 'multiply';
		$cmd[] = sprintf('%.3f', $opacity);
		$cmd[] = '+channel';
		$cmd[] = '-write';
		$cmd[] = 'mpr:wm_tile';
		$cmd[] = '+delete';
		$cmd[] = ')';
		$cmd[] = '(';
		$cmd[] = '-size';
		$cmd[] = sprintf('%dx%d', $outW, $outH);
		$cmd[] = 'tile:mpr:wm_tile';
		$cmd[] = ')';
		$cmd[] = '-compose';
		$cmd[] = 'Over';
		$cmd[] = '-composite';
	}

	private function resolveTargetFormat(string $sourceMimeType, string $requestedFormat): string
	{
		if ('original' === $requestedFormat) {
			return self::MIME_TO_FORMAT[$sourceMimeType] ?? 'jpg';
		}
		if ('jpeg' === $requestedFormat) {
			return 'jpg';
		}

		return $requestedFormat;
	}

	/**
	 * @return list<string>
	 */
	private function getSupportedFormats(): array
	{
		if (null !== $this->supportedFormats) {
			return $this->supportedFormats;
		}

		if (null !== $this->formatDetector) {
			$this->supportedFormats = ($this->formatDetector)();

			return $this->supportedFormats;
		}

		try {
			$process = new Process(['magick', '-list', 'format']);
			$process->setTimeout(10)->run();
			if ($process->isSuccessful()) {
				$this->supportedFormats = ImageThumbnailProcessor::parseFormatListOutput($process->getOutput());

				return $this->supportedFormats;
			}
		} catch (\Throwable) {
			// Fall through to empty list.
		}

		$this->supportedFormats = [];

		return $this->supportedFormats;
	}

	/**
	 * @param list<string> $command
	 */
	private function runCommand(array $command): void
	{
		if (null !== $this->commandRunner) {
			($this->commandRunner)($command);

			return;
		}

		$process = new Process($command);
		$process->setTimeout(self::PROCESS_TIMEOUT_SECONDS)->run();
		if (!$process->isSuccessful()) {
			$err = trim($process->getErrorOutput());
			throw new \RuntimeException(sprintf('ImageMagick edit rendering failed: %s', '' !== $err ? $err : 'unknown error'));
		}
	}

	private static function hexToRgbaString(string $hex, float $opacity): string
	{
		$clean = ltrim($hex, '#');
		$r = (int) hexdec(substr($clean, 0, 2));
		$g = (int) hexdec(substr($clean, 2, 2));
		$b = (int) hexdec(substr($clean, 4, 2));

		return sprintf('rgba(%d,%d,%d,%.3f)', $r, $g, $b, max(0.05, min(1.0, $opacity)));
	}
}
