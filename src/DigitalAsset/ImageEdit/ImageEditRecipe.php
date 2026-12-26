<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\ImageEdit;

/**
 * Immutable value object representing a validated non-destructive image edit recipe.
 *
 * Coordinates are normalized in `[0.0, 1.0]`:
 * - `crop` is relative to the post-rotate/flip image space.
 * - `redactions` are relative to the post-crop image space.
 */
final readonly class ImageEditRecipe
{
	public const CURRENT_VERSION = 1;

	/** @var list<int> */
	public const ALLOWED_ROTATIONS = [0, 90, 180, 270];

	/** @var list<string> */
	public const ALLOWED_ASPECT_RATIOS = [
		'free',
		'1:1',
		'4:3',
		'3:2',
		'16:9',
		'9:16',
		'4:5',
		'21:9',
	];

	/** @var list<string> */
	public const ALLOWED_REDACTION_MODES = ['solid', 'blur', 'pixelate'];

	/** @var list<string> */
	public const ALLOWED_WATERMARK_POSITIONS = [
		'top-left',
		'top-center',
		'top-right',
		'center-left',
		'center',
		'center-right',
		'bottom-left',
		'bottom-center',
		'bottom-right',
		'tile',
	];

	/** @var list<string> */
	public const ALLOWED_OUTPUT_FORMATS = ['original', 'jpeg', 'png', 'webp', 'avif'];

	/**
	 * @param array{x: float, y: float, width: float, height: float}|null                                                                                   $crop
	 * @param list<array{shape: 'rect', x: float, y: float, width: float, height: float, mode: 'solid'|'blur'|'pixelate', color: string, strength: int}>    $redactions
	 * @param array{type: 'text'|'image', opacity: float, position: string, scale: float, margin: float, text?: string, color?: string, assetId?: int}|null $watermark
	 * @param array{format: 'original'|'jpeg'|'png'|'webp'|'avif', quality: int, maxWidth: ?int, maxHeight: ?int}                                           $output
	 */
	public function __construct(
		public int $version = self::CURRENT_VERSION,
		public int $rotate = 0,
		public bool $flipH = false,
		public bool $flipV = false,
		public ?string $aspectRatio = 'free',
		public ?array $crop = null,
		public array $redactions = [],
		public ?array $watermark = null,
		public array $output = [
			'format' => 'original',
			'quality' => 85,
			'maxWidth' => null,
			'maxHeight' => null,
		],
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'version' => $this->version,
			'rotate' => $this->rotate,
			'flipH' => $this->flipH,
			'flipV' => $this->flipV,
			'aspectRatio' => $this->aspectRatio,
			'crop' => $this->crop,
			'redactions' => $this->redactions,
			'watermark' => $this->watermark,
			'output' => $this->output,
		];
	}
}
