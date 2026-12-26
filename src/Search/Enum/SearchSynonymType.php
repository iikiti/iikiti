<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Enum;

/**
 * Type of query-time synonym or typo override rule.
 */
enum SearchSynonymType: string
{
	case Equivalent = 'equivalent';
	case OneWay = 'one_way';
	case TypoOverride = 'typo_override';

	public function getLabel(): string
	{
		return match ($this) {
			self::Equivalent => 'Equivalent (Two-way)',
			self::OneWay => 'One-way Expansion',
			self::TypoOverride => 'Typo Override',
		};
	}
}
