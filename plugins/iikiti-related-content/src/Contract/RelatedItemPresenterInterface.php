<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

use iikiti\CMS\Entity\DbObject;

/**
 * SPI for mapping DbObject subtypes to public-safe RelatedItemView DTOs in batch.
 *
 * Tagged via `RelatedContentBundle::build()` (`registerForAutoconfiguration`).
 */
interface RelatedItemPresenterInterface
{
	public function supports(string $objectType): bool;

	public function isEligible(DbObject $object): bool;

	/**
	 * @param list<DbObject> $objects
	 *
	 * @return array<int, RelatedItemView> Keyed by object ID
	 */
	public function presentMany(array $objects): array;
}
