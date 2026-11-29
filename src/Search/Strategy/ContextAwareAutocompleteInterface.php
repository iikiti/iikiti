<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Strategy;

use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Service\SearchParams;

/**
 * Optional extension for {@see SearchEngineInterface} adapters that enforce
 * site-scoping and object-type filtering during autocomplete queries.
 */
interface ContextAwareAutocompleteInterface
{
	/**
	 * @return list<array{id:int|string, type:string, label:string}>
	 */
	public function autocompleteWithParams(SearchIndex $config, string $query, int $limit, SearchParams $params): array;
}
