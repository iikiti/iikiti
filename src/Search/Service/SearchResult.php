<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Service;

/**
 * The result of executing a search query.
 */
final readonly class SearchResult
{
	/**
	 * @param list<SearchHit>           $hits               Ordered list of matching hits
	 * @param int                       $total              Total matches (before limit/offset)
	 * @param int                       $limit              Applied limit
	 * @param int                       $offset             Applied offset
	 * @param array<string,int>         $facets             Facet name => count
	 * @param float                     $elapsedMs          Query execution time in milliseconds
	 * @param string                    $mode               Effective search mode executed (lexical, hybrid, semantic)
	 * @param bool                      $degraded           Whether hybrid/semantic execution fell back to lexical FTS
	 * @param ?string                   $degradedReason     Diagnostic reason when degraded (admin-only)
	 * @param ?string                   $rewrittenQuery     Canonical query after typo override (null when unchanged)
	 * @param list<array<string,mixed>> $banners            Active scheduled structured banners
	 * @param ?array<string,mixed>      $merchandisingDebug Admin explain breakdown (only when includeScoreDetails = true)
	 */
	public function __construct(
		public array $hits = [],
		public int $total = 0,
		public int $limit = 20,
		public int $offset = 0,
		public array $facets = [],
		public float $elapsedMs = 0.0,
		public string $mode = SearchParams::MODE_LEXICAL,
		public bool $degraded = false,
		public ?string $degradedReason = null,
		public ?string $rewrittenQuery = null,
		public array $banners = [],
		public ?array $merchandisingDebug = null,
	) {
	}

	/**
	 * @return list<SearchHit>
	 */
	public function getHits(): array
	{
		return $this->hits;
	}
}
