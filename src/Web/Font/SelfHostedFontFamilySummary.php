<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Font;

/**
 * Immutable read-only summary of a managed self-hosted font family exposed
 * through {@see SelfHostedFontCatalogInterface} so plugins like
 * `iikiti-design-tokens` and the Block Editor remain decoupled from `iikiti-fonts`.
 */
final readonly class SelfHostedFontFamilySummary
{
	/**
	 * @param list<string>                                                                                                                                       $fallbackStack
	 * @param list<array{weight:string,style:string,stretch:string,isVariable:bool,axes:list<array{tag:string,min:float,default:float,max:float}>,preload:bool}> $variants
	 */
	public function __construct(
		public int $id,
		public string $slug,
		public string $familyName,
		public string $category,
		public array $fallbackStack,
		public string $fontDisplay,
		public string $subsetMode,
		public array $variants,
		public string $scopeType = 'global',
		public int $scopeId = 0,
	) {
	}

	/**
	 * CSS-safe font-family stack using single quotes to stay compatible with
	 * `BlockRenderer::mergeRootAttributes()` double-quoted style attributes.
	 */
	public function toCssStack(): string
	{
		$parts = [];
		$escapedName = str_replace(['"', "'", ';', '{', '}', '<', '>', '\\'], '', $this->familyName);
		if ('' !== $escapedName) {
			$parts[] = str_contains($escapedName, ' ') ? "'".$escapedName."'" : $escapedName;
		}
		foreach ($this->fallbackStack as $fallback) {
			$clean = trim(str_replace(['"', "'", ';', '{', '}', '<', '>', '\\'], '', $fallback));
			if ('' === $clean) {
				continue;
			}
			$parts[] = str_contains($clean, ' ') ? "'".$clean."'" : $clean;
		}

		return implode(', ', $parts);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'slug' => $this->slug,
			'familyName' => $this->familyName,
			'category' => $this->category,
			'fallbackStack' => $this->fallbackStack,
			'cssStack' => $this->toCssStack(),
			'fontDisplay' => $this->fontDisplay,
			'subsetMode' => $this->subsetMode,
			'scopeType' => $this->scopeType,
			'scopeId' => $this->scopeId,
			'variants' => $this->variants,
		];
	}
}
