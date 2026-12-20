<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\Font\SelfHostedFontCatalogInterface;
use iikiti\CMS\Web\Font\SelfHostedFontFamilySummary;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;

/**
 * Implements the core {@see SelfHostedFontCatalogInterface} SPI so
 * `iikiti-design-tokens` and other plugins discover managed self-hosted fonts
 * without a hard dependency on `iikiti-fonts`.
 */
final readonly class FontsCatalogService implements SelfHostedFontCatalogInterface
{
	public function __construct(
		private FontFamilyRepository $repository,
	) {
	}

	#[\Override]
	public function listFamiliesForSite(?Site $site): array
	{
		$summaries = [];
		foreach ($this->repository->getEffectiveSnapshotsForSite($site) as $family) {
			$variants = [];
			foreach (is_array($family['variants'] ?? null) ? $family['variants'] : [] as $variant) {
				if (!is_array($variant)) {
					continue;
				}
				/** @var list<array{tag:string,min:float,default:float,max:float}> $axes */
				$axes = is_array($variant['axes'] ?? null) ? array_values($variant['axes']) : [];
				$variants[] = [
					'weight' => (string) ($variant['weight'] ?? '400'),
					'style' => (string) ($variant['style'] ?? 'normal'),
					'stretch' => (string) ($variant['stretch'] ?? '100%'),
					'isVariable' => (bool) ($variant['isVariable'] ?? false),
					'axes' => $axes,
					'preload' => (bool) ($variant['preload'] ?? false),
				];
			}

			/** @var list<string> $fallbackStack */
			$fallbackStack = is_array($family['fallbackStack'] ?? null) ? array_values($family['fallbackStack']) : ['sans-serif'];

			$summaries[] = new SelfHostedFontFamilySummary(
				id: (int) ($family['id'] ?? 0),
				slug: (string) ($family['slug'] ?? ''),
				familyName: (string) ($family['familyName'] ?? ''),
				category: (string) ($family['category'] ?? 'sans-serif'),
				fallbackStack: $fallbackStack,
				fontDisplay: (string) ($family['fontDisplay'] ?? 'swap'),
				subsetMode: (string) ($family['subsetMode'] ?? 'unicode_range'),
				variants: $variants,
				scopeType: (string) ($family['scopeType'] ?? 'global'),
				scopeId: (int) ($family['scopeId'] ?? 0),
			);
		}

		return $summaries;
	}

	#[\Override]
	public function managesFamily(string $familyName, ?Site $site): bool
	{
		$target = strtolower(trim($familyName, " \t\n\r\0\x0B\"'"));
		if ('' === $target) {
			return false;
		}

		foreach ($this->repository->getEffectiveSnapshotsForSite($site) as $family) {
			$name = strtolower(trim((string) ($family['familyName'] ?? '')));
			if ($name === $target) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	public function getCatalogVersion(): string
	{
		return (string) $this->repository->getCatalogGeneration();
	}
}
