<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

/**
 * Resolved, render-ready navigation menu item node.
 */
final readonly class ResolvedNavigationMenuItem
{
	/**
	 * @param list<self> $children
	 */
	public function __construct(
		public string $id,
		public string $type,
		public string $label,
		public ?string $url = null,
		public ?int $targetId = null,
		public ?string $targetType = null,
		public bool $openInNewTab = false,
		public string $rel = '',
		public string $cssClass = '',
		public ?string $icon = null,
		public ?string $ariaLabel = null,
		public bool $active = false,
		public bool $activeTrail = false,
		public array $children = [],
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'type' => $this->type,
			'label' => $this->label,
			'url' => $this->url,
			'targetId' => $this->targetId,
			'targetType' => $this->targetType,
			'openInNewTab' => $this->openInNewTab,
			'rel' => $this->rel,
			'cssClass' => $this->cssClass,
			'icon' => $this->icon,
			'ariaLabel' => $this->ariaLabel,
			'active' => $this->active,
			'activeTrail' => $this->activeTrail,
			'children' => array_map(static fn (self $child): array => $child->toArray(), $this->children),
		];
	}
}
