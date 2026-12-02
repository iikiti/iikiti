<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Ocr;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OcrResult
{
	public const ENGINE_NONE = 'none';
	public const ENGINE_LOCAL_TESSERACT = 'local_tesseract';
	public const ENGINE_VISION_LLM = 'vision_llm';

	public function __construct(
		public string $engine = self::ENGINE_NONE,
		public ?string $ocrText = null,
		public ?string $textExcerpt = null,
		public ?string $coverImageBytes = null,
		public ?string $coverImageMimeType = null,
	) {
	}
}
