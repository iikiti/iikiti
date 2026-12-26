<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Enum;

/**
 * Ranking action applied to a target object by a merchandising rule.
 */
enum SearchMerchandisingTargetAction: string
{
	case Pin = 'pin';
	case Boost = 'boost';
	case Demote = 'demote';
	case Hide = 'hide';

	public function getLabel(): string
	{
		return match ($this) {
			self::Pin => 'Pin to Position',
			self::Boost => 'Boost Score',
			self::Demote => 'Demote Score',
			self::Hide => 'Hide from Results',
		};
	}
}
