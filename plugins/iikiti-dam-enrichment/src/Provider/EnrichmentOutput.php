<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class EnrichmentOutput
{
	/**
	 * @param array<string,string> $alt
	 * @param array<string,string> $description
	 * @param list<string>         $tags
	 */
	public function __construct(
		public array $alt,
		public array $description,
		public array $tags,
		public bool $decorative = false,
		public ?string $ocrText = null,
	) {
	}
}
