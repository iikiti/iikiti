<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Enum;

/**
 * How a merchandising rule matches the normalized search query.
 */
enum SearchMerchandisingMatchType: string
{
	case Exact = 'exact';
	case Contains = 'contains';
	case StartsWith = 'starts_with';
	case Regex = 'regex';
	case AllQueries = 'all_queries';

	public function getLabel(): string
	{
		return match ($this) {
			self::Exact => 'Exact Match',
			self::Contains => 'Contains',
			self::StartsWith => 'Starts With',
			self::Regex => 'Regular Expression',
			self::AllQueries => 'All Queries',
		};
	}
}
