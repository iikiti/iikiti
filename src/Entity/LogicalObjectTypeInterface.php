<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

/**
 * Implemented by dynamic {@see DbObject} subtypes (such as {@see CustomContentEntry})
 * whose logical object type (`ct_<slug>`) differs from their Doctrine STI
 * discriminator (`customcontententry`).
 */
interface LogicalObjectTypeInterface
{
	public function getLogicalObjectType(): string;
}
