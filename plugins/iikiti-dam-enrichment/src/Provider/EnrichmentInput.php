<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class EnrichmentInput
{
	/**
	 * @param list<string> $targetLocales
	 */
	public function __construct(
		public string $title,
		public string $mimeType,
		public array $targetLocales,
		public int $maxTags = 8,
		public ?string $imageBytes = null,
		public ?string $imageMimeType = null,
		public ?string $textExcerpt = null,
		public bool $requestOcr = false,
	) {
	}
}
