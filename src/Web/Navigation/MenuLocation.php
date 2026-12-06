<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

/**
 * Named theme/site slot where a {@see \iikiti\CMS\Entity\Object\NavigationMenu}
 * can be assigned (e.g. `primary`, `footer`, `sidebar`).
 */
final readonly class MenuLocation
{
	public function __construct(
		public string $slug,
		public string $label,
		public string $description = '',
	) {
	}

	/** @return array{slug:string,label:string,description:string} */
	public function toArray(): array
	{
		return [
			'slug' => $this->slug,
			'label' => $this->label,
			'description' => $this->description,
		];
	}
}
