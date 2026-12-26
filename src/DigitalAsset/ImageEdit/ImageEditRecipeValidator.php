<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\ImageEdit;

/**
 * Strictly validates and normalizes raw JSON image edit recipes and custom variant keys.
 */
final class ImageEditRecipeValidator
{
	public const MAX_REDACTIONS = 50;
	public const MAX_WATERMARK_TEXT_LENGTH = 120;
	public const MAX_OUTPUT_DIMENSION = 4096;
	public const MIN_OUTPUT_DIMENSION = 16;
	public const VARIANT_KEY_PATTERN = '/^edit_[a-z0-9][a-z0-9_-]{0,58}$/';

	/**
	 * Validates a raw decoded JSON recipe array into an immutable {@see ImageEditRecipe}.
	 *
	 * @param array<mixed> $raw
	 */
	public function validate(array $raw): ImageEditRecipe
	{
		$version = $raw['version'] ?? ImageEditRecipe::CURRENT_VERSION;
		if (!is_int($version) && !(is_string($version) && ctype_digit($version))) {
			throw new \InvalidArgumentException('Recipe version must be an integer.');
		}
		$versionInt = (int) $version;
		if (ImageEditRecipe::CURRENT_VERSION !== $versionInt) {
			throw new \InvalidArgumentException(sprintf('Unsupported recipe version %d.', $versionInt));
		}

		$rawRotate = $raw['rotate'] ?? 0;
		if (!is_int($rawRotate) && !(is_string($rawRotate) && ctype_digit($rawRotate))) {
			throw new \InvalidArgumentException('rotate must be one of 0, 90, 180, or 270.');
		}
		$rotate = (int) $rawRotate;
		if (!in_array($rotate, ImageEditRecipe::ALLOWED_ROTATIONS, true)) {
			throw new \InvalidArgumentException('rotate must be one of 0, 90, 180, or 270.');
		}

		$flipH = (bool) ($raw['flipH'] ?? false);
		$flipV = (bool) ($raw['flipV'] ?? false);

		$aspectRatio = null;
		if (isset($raw['aspectRatio'])) {
			if (!is_string($raw['aspectRatio'])) {
				throw new \InvalidArgumentException('aspectRatio must be a string.');
			}
			$ar = trim($raw['aspectRatio']);
			if ('' !== $ar) {
				if (!in_array($ar, ImageEditRecipe::ALLOWED_ASPECT_RATIOS, true)) {
					throw new \InvalidArgumentException(sprintf('Unsupported aspectRatio "%s".', $ar));
				}
				$aspectRatio = $ar;
			}
		}

		$crop = $this->validateCrop($raw['crop'] ?? null);
		$redactions = $this->validateRedactions($raw['redactions'] ?? []);
		$watermark = $this->validateWatermark($raw['watermark'] ?? null);
		$output = $this->validateOutput($raw['output'] ?? []);

		return new ImageEditRecipe(
			version: $versionInt,
			rotate: $rotate,
			flipH: $flipH,
			flipV: $flipV,
			aspectRatio: $aspectRatio ?? 'free',
			crop: $crop,
			redactions: $redactions,
			watermark: $watermark,
			output: $output,
		);
	}

	/**
	 * Validates and normalizes a custom variant key (`edit_<slug>`).
	 */
	public function validateVariantKey(string $variantKey): string
	{
		$normalized = strtolower(trim($variantKey));
		if (1 !== preg_match(self::VARIANT_KEY_PATTERN, $normalized)) {
			throw new \InvalidArgumentException('variantKey must start with "edit_" and contain only lowercase letters, digits, underscores, or hyphens (max 64 chars).');
		}

		return $normalized;
	}

	/**
	 * @return array{x: float, y: float, width: float, height: float}|null
	 */
	private function validateCrop(mixed $raw): ?array
	{
		if (null === $raw) {
			return null;
		}
		if (!is_array($raw)) {
			throw new \InvalidArgumentException('crop must be an object or null.');
		}

		$x = $this->finiteFloat($raw['x'] ?? null, 'crop.x');
		$y = $this->finiteFloat($raw['y'] ?? null, 'crop.y');
		$w = $this->finiteFloat($raw['width'] ?? null, 'crop.width');
		$h = $this->finiteFloat($raw['height'] ?? null, 'crop.height');

		if ($x < 0.0 || $x > 1.0 || $y < 0.0 || $y > 1.0) {
			throw new \InvalidArgumentException('crop.x and crop.y must be within [0, 1].');
		}
		if ($w < 0.01 || $w > 1.0 || $h < 0.01 || $h > 1.0) {
			throw new \InvalidArgumentException('crop.width and crop.height must be within [0.01, 1].');
		}
		if ($x + $w > 1.0005 || $y + $h > 1.0005) {
			throw new \InvalidArgumentException('crop rectangle must stay within image bounds [0, 1].');
		}

		$w = min($w, 1.0 - $x);
		$h = min($h, 1.0 - $y);

		return [
			'x' => round($x, 6),
			'y' => round($y, 6),
			'width' => round($w, 6),
			'height' => round($h, 6),
		];
	}

	/**
	 * @return list<array{shape: 'rect', x: float, y: float, width: float, height: float, mode: 'solid'|'blur'|'pixelate', color: string, strength: int}>
	 */
	private function validateRedactions(mixed $raw): array
	{
		if (null === $raw || [] === $raw) {
			return [];
		}
		if (!is_array($raw) || !array_is_list($raw)) {
			throw new \InvalidArgumentException('redactions must be a list of rectangle objects.');
		}
		if (count($raw) > self::MAX_REDACTIONS) {
			throw new \InvalidArgumentException(sprintf('At most %d redaction regions are allowed.', self::MAX_REDACTIONS));
		}

		$out = [];
		foreach ($raw as $idx => $entry) {
			if (!is_array($entry)) {
				throw new \InvalidArgumentException(sprintf('redactions[%d] must be an object.', $idx));
			}

			$shape = $entry['shape'] ?? 'rect';
			if ('rect' !== $shape) {
				throw new \InvalidArgumentException(sprintf('redactions[%d].shape must be "rect".', $idx));
			}

			$x = $this->finiteFloat($entry['x'] ?? null, sprintf('redactions[%d].x', $idx));
			$y = $this->finiteFloat($entry['y'] ?? null, sprintf('redactions[%d].y', $idx));
			$w = $this->finiteFloat($entry['width'] ?? null, sprintf('redactions[%d].width', $idx));
			$h = $this->finiteFloat($entry['height'] ?? null, sprintf('redactions[%d].height', $idx));

			if ($x < 0.0 || $x > 1.0 || $y < 0.0 || $y > 1.0 || $w < 0.005 || $h < 0.005 || $x + $w > 1.0005 || $y + $h > 1.0005) {
				throw new \InvalidArgumentException(sprintf('redactions[%d] coordinates must be within [0, 1] and at least 0.005 wide/tall.', $idx));
			}
			$w = min($w, 1.0 - $x);
			$h = min($h, 1.0 - $y);

			$modeRaw = is_string($entry['mode'] ?? null) ? strtolower(trim($entry['mode'])) : '';
			if (!in_array($modeRaw, ImageEditRecipe::ALLOWED_REDACTION_MODES, true)) {
				throw new \InvalidArgumentException(sprintf('redactions[%d].mode must be solid, blur, or pixelate.', $idx));
			}
			/** @var 'solid'|'blur'|'pixelate' $mode */
			$mode = $modeRaw;

			$color = '#000000';
			if (isset($entry['color'])) {
				if (!is_string($entry['color'])) {
					throw new \InvalidArgumentException(sprintf('redactions[%d].color must be a hex color string.', $idx));
				}
				$candidate = strtolower(trim($entry['color']));
				if (1 !== preg_match('/^#[0-9a-f]{6}$/', $candidate)) {
					throw new \InvalidArgumentException(sprintf('redactions[%d].color must match #rrggbb.', $idx));
				}
				$color = $candidate;
			}

			$rawStrength = $entry['strength'] ?? 40;
			if (!is_int($rawStrength) && !is_float($rawStrength) && !(is_string($rawStrength) && is_numeric($rawStrength))) {
				throw new \InvalidArgumentException(sprintf('redactions[%d].strength must be a number.', $idx));
			}
			$strength = max(1, min(100, (int) round((float) $rawStrength)));

			$out[] = [
				'shape' => 'rect',
				'x' => round($x, 6),
				'y' => round($y, 6),
				'width' => round($w, 6),
				'height' => round($h, 6),
				'mode' => $mode,
				'color' => $color,
				'strength' => $strength,
			];
		}

		return $out;
	}

	/**
	 * @return array{type: 'text'|'image', opacity: float, position: string, scale: float, margin: float, text?: string, color?: string, assetId?: int}|null
	 */
	private function validateWatermark(mixed $raw): ?array
	{
		if (null === $raw) {
			return null;
		}
		if (!is_array($raw)) {
			throw new \InvalidArgumentException('watermark must be an object or null.');
		}

		$typeRaw = is_string($raw['type'] ?? null) ? strtolower(trim($raw['type'])) : '';
		if ('' === $typeRaw || 'none' === $typeRaw) {
			return null;
		}
		if (!in_array($typeRaw, ['text', 'image'], true)) {
			throw new \InvalidArgumentException('watermark.type must be "text" or "image".');
		}
		/** @var 'text'|'image' $type */
		$type = $typeRaw;

		$opacity = max(0.05, min(1.0, $this->finiteFloat($raw['opacity'] ?? 0.5, 'watermark.opacity')));
		$scale = max(0.05, min(1.0, $this->finiteFloat($raw['scale'] ?? 0.25, 'watermark.scale')));
		$margin = max(0.0, min(0.25, $this->finiteFloat($raw['margin'] ?? 0.04, 'watermark.margin')));

		$position = is_string($raw['position'] ?? null) ? strtolower(trim($raw['position'])) : 'bottom-right';
		if (!in_array($position, ImageEditRecipe::ALLOWED_WATERMARK_POSITIONS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported watermark position "%s".', $position));
		}

		if ('text' === $type) {
			$rawText = $raw['text'] ?? '';
			if (!is_string($rawText)) {
				throw new \InvalidArgumentException('watermark.text must be a string.');
			}
			// Strip ASCII control characters to prevent terminal/ImageMagick weirdness.
			$sanitizedText = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $rawText) ?? '';
			$sanitizedText = trim($sanitizedText);
			if ('' === $sanitizedText) {
				throw new \InvalidArgumentException('watermark.text cannot be empty for text watermarks.');
			}
			if (mb_strlen($sanitizedText) > self::MAX_WATERMARK_TEXT_LENGTH) {
				throw new \InvalidArgumentException(sprintf('watermark.text must not exceed %d characters.', self::MAX_WATERMARK_TEXT_LENGTH));
			}

			$color = '#ffffff';
			if (isset($raw['color'])) {
				if (!is_string($raw['color'])) {
					throw new \InvalidArgumentException('watermark.color must be a hex color string.');
				}
				$candidate = strtolower(trim($raw['color']));
				if (1 !== preg_match('/^#[0-9a-f]{6}$/', $candidate)) {
					throw new \InvalidArgumentException('watermark.color must match #rrggbb.');
				}
				$color = $candidate;
			}

			return [
				'type' => 'text',
				'text' => $sanitizedText,
				'color' => $color,
				'opacity' => round($opacity, 3),
				'position' => $position,
				'scale' => round($scale, 3),
				'margin' => round($margin, 3),
			];
		}

		$rawAssetId = $raw['assetId'] ?? null;
		if (!is_int($rawAssetId) && !(is_string($rawAssetId) && ctype_digit($rawAssetId))) {
			throw new \InvalidArgumentException('watermark.assetId must be a positive integer for image watermarks.');
		}
		$assetId = (int) $rawAssetId;
		if ($assetId < 1) {
			throw new \InvalidArgumentException('watermark.assetId must be a positive integer for image watermarks.');
		}

		return [
			'type' => 'image',
			'assetId' => $assetId,
			'opacity' => round($opacity, 3),
			'position' => $position,
			'scale' => round($scale, 3),
			'margin' => round($margin, 3),
		];
	}

	/**
	 * @return array{format: 'original'|'jpeg'|'png'|'webp'|'avif', quality: int, maxWidth: ?int, maxHeight: ?int}
	 */
	private function validateOutput(mixed $raw): array
	{
		if (null === $raw || [] === $raw) {
			return [
				'format' => 'original',
				'quality' => 85,
				'maxWidth' => null,
				'maxHeight' => null,
			];
		}
		if (!is_array($raw)) {
			throw new \InvalidArgumentException('output must be an object.');
		}

		$formatRaw = is_string($raw['format'] ?? null) ? strtolower(trim($raw['format'])) : 'original';
		if ('jpg' === $formatRaw) {
			$formatRaw = 'jpeg';
		}
		if (!in_array($formatRaw, ImageEditRecipe::ALLOWED_OUTPUT_FORMATS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported output format "%s".', $formatRaw));
		}
		/** @var 'original'|'jpeg'|'png'|'webp'|'avif' $format */
		$format = $formatRaw;

		$rawQuality = $raw['quality'] ?? 85;
		if (!is_int($rawQuality) && !(is_string($rawQuality) && ctype_digit($rawQuality))) {
			throw new \InvalidArgumentException('output.quality must be an integer between 1 and 100.');
		}
		$quality = max(1, min(100, (int) $rawQuality));

		$maxWidth = $this->optionalDimension($raw['maxWidth'] ?? null, 'output.maxWidth');
		$maxHeight = $this->optionalDimension($raw['maxHeight'] ?? null, 'output.maxHeight');

		return [
			'format' => $format,
			'quality' => $quality,
			'maxWidth' => $maxWidth,
			'maxHeight' => $maxHeight,
		];
	}

	private function optionalDimension(mixed $value, string $field): ?int
	{
		if (null === $value || '' === $value) {
			return null;
		}
		if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
			throw new \InvalidArgumentException(sprintf('%s must be an integer between %d and %d.', $field, self::MIN_OUTPUT_DIMENSION, self::MAX_OUTPUT_DIMENSION));
		}
		$int = (int) $value;
		if ($int < self::MIN_OUTPUT_DIMENSION || $int > self::MAX_OUTPUT_DIMENSION) {
			throw new \InvalidArgumentException(sprintf('%s must be between %d and %d.', $field, self::MIN_OUTPUT_DIMENSION, self::MAX_OUTPUT_DIMENSION));
		}

		return $int;
	}

	private function finiteFloat(mixed $value, string $field): float
	{
		if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
			throw new \InvalidArgumentException(sprintf('%s must be a numeric value.', $field));
		}
		$float = (float) $value;
		if (!is_finite($float)) {
			throw new \InvalidArgumentException(sprintf('%s must be a finite number.', $field));
		}

		return $float;
	}
}
