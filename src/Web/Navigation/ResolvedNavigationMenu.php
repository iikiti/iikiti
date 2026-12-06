<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

/**
 * Resolved navigation menu ready for Twig rendering or Delivery API output.
 */
final readonly class ResolvedNavigationMenu
{
	/**
	 * @param list<ResolvedNavigationMenuItem> $items
	 * @param list<string>                     $cacheTags
	 */
	public function __construct(
		public int $id,
		public string $slug,
		public string $name,
		public ?string $location,
		public array $items,
		public array $cacheTags = [],
		public bool $isPersonalized = false,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'slug' => $this->slug,
			'name' => $this->name,
			'location' => $this->location,
			'items' => array_map(static fn (ResolvedNavigationMenuItem $item): array => $item->toArray(), $this->items),
		];
	}
}
