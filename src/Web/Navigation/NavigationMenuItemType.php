<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

/**
 * Supported item types for {@see \iikiti\CMS\Entity\Object\NavigationMenuItem}.
 */
enum NavigationMenuItemType: string
{
	case OBJECT = 'object';
	case CUSTOM_URL = 'custom_url';
	case HEADING = 'heading';
	case PAGE_TREE = 'page_tree';
	case TAXONOMY_TERMS = 'taxonomy_terms';

	/** @return list<string> */
	public static function values(): array
	{
		return array_map(static fn (self $t): string => $t->value, self::cases());
	}
}
