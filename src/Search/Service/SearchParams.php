<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Service;

use iikiti\CMS\Search\Merchandising\SearchMerchandisingPlan;

/**
 * Parameters that control how a search query is executed.
 *
 * This value object is passed through the search pipeline: the SearchService
 * resolves the active SearchIndex config for the current site, applies the
 * appropriate filters, and delegates to the SearchEngineInterface.
 */
final readonly class SearchParams
{
	public const MODE_HYBRID = 'hybrid';
	public const MODE_LEXICAL = 'lexical';
	public const MODE_SEMANTIC = 'semantic';

	/** @var list<string> */
	public const ALLOWED_MODES = [
		self::MODE_HYBRID,
		self::MODE_LEXICAL,
		self::MODE_SEMANTIC,
	];

	public function __construct(
		public ?int $limit = 20,
		public ?int $offset = 0,
		public ?string $language = null,
		public ?string $queryType = null,
		public bool $highlight = true,
		/** @var array<string,mixed> */
		public array $filters = [],
		/** @var array<string,mixed> */
		public array $extraCriteria = [],
		public ?string $sort = null,
		public ?string $direction = 'desc',
		public ?string $analyzer = null,
		public ?int $minWordLength = null,
		public int|string|null $assetSiteId = null,
		public bool $includePrivateAssets = false,
		public ?string $mode = null,
		public bool $includeScoreDetails = false,
		/** @var list<string>|null */
		public ?array $allowedTypes = null,
		public bool $includeAllSites = false,
		public bool $viewerAuthenticated = false,
		public bool $viewerIsSiteAdmin = false,
		/** @var list<int> */
		public array $viewerGroupIds = [],
		public string $siteDefaultAccessMode = 'public',
		/** @var list<int> */
		public array $siteDefaultGroupIds = [],
		public bool $applySectionAccess = true,
		public ?SearchMerchandisingPlan $merchandisingPlan = null,
		/** @var list<array{objectType: string, objectId: int}> */
		public array $merchandisingExcludedTargets = [],
		public ?\DateTimeImmutable $merchandisingPreviewAt = null,
		public bool $applyMerchandising = true,
	) {
	}

	/**
	 * @param list<array{objectType: string, objectId: int}> $excludedTargets
	 */
	#[\NoDiscard]
	public function withMerchandising(
		?SearchMerchandisingPlan $plan,
		array $excludedTargets = [],
		?int $limit = null,
		?int $offset = null,
	): self {
		return clone($this, [
			'merchandisingPlan' => $plan,
			'merchandisingExcludedTargets' => $excludedTargets,
			'limit' => $limit ?? $this->limit,
			'offset' => $offset ?? $this->offset,
		]);
	}

	#[\NoDiscard]
	public function withAnonymousPreview(?\DateTimeImmutable $previewAt = null, bool $includeScoreDetails = true): self
	{
		return clone($this, [
			'includePrivateAssets' => false,
			'includeAllSites' => false,
			'includeScoreDetails' => $includeScoreDetails,
			'merchandisingPreviewAt' => $previewAt,
			'viewerAuthenticated' => false,
			'viewerIsSiteAdmin' => false,
			'viewerGroupIds' => [],
			'applySectionAccess' => true,
			'applyMerchandising' => true,
		]);
	}

	/**
	 * @param list<string>|null $allowedTypes
	 * @param list<int>         $viewerGroupIds
	 * @param list<int>         $siteDefaultGroupIds
	 */
	#[\NoDiscard]
	public function withAssetAccess(
		int|string|null $siteId,
		bool $includePrivate,
		bool $includeAllSites = false,
		?array $allowedTypes = null,
		bool $viewerAuthenticated = false,
		bool $viewerIsSiteAdmin = false,
		array $viewerGroupIds = [],
		string $siteDefaultAccessMode = 'public',
		array $siteDefaultGroupIds = [],
		bool $applySectionAccess = true,
	): self {
		return clone($this, [
			'assetSiteId' => $siteId,
			'includePrivateAssets' => $includePrivate,
			'allowedTypes' => $allowedTypes ?? $this->allowedTypes,
			'includeAllSites' => $includeAllSites,
			'viewerAuthenticated' => $viewerAuthenticated,
			'viewerIsSiteAdmin' => $viewerIsSiteAdmin,
			'viewerGroupIds' => $viewerGroupIds,
			'siteDefaultAccessMode' => $siteDefaultAccessMode,
			'siteDefaultGroupIds' => $siteDefaultGroupIds,
			'applySectionAccess' => $applySectionAccess,
		]);
	}

	/**
	 * Build SearchParams from an options array (used by repository search() and HTTP controllers).
	 *
	 * Note: `includeAllSites` is intentionally never populated from generic `$options`
	 * so only explicitly verified admin callers can enable cross-site queries.
	 *
	 * @param array<string,mixed> $options
	 */
	public static function fromOptions(array $options): self
	{
		$mode = null;
		if (isset($options['mode']) && is_string($options['mode'])) {
			$candidate = strtolower(trim($options['mode']));
			if (in_array($candidate, self::ALLOWED_MODES, true)) {
				$mode = $candidate;
			}
		}

		$allowedTypes = null;
		if (isset($options['allowedTypes']) && is_array($options['allowedTypes'])) {
			$normalized = [];
			foreach ($options['allowedTypes'] as $type) {
				if (is_string($type) && '' !== trim($type)) {
					$normalized[] = strtolower(trim($type));
				}
			}
			$allowedTypes = array_values(array_unique($normalized));
		}

		return new self(
			limit: isset($options['limit']) ? (int) $options['limit'] : 20,
			offset: isset($options['offset']) ? (int) $options['offset'] : 0,
			language: isset($options['language']) ? (string) $options['language'] : null,
			queryType: isset($options['queryType']) ? (string) $options['queryType'] : null,
			highlight: (bool) ($options['highlight'] ?? true),
			filters: isset($options['filters']) && is_array($options['filters']) ? $options['filters'] : [],
			extraCriteria: isset($options['criteria']) && is_array($options['criteria']) ? $options['criteria'] : [],
			sort: isset($options['sort']) ? (string) $options['sort'] : null,
			direction: isset($options['direction']) ? (string) $options['direction'] : 'desc',
			analyzer: isset($options['analyzer']) ? (string) $options['analyzer'] : null,
			minWordLength: isset($options['minWordLength']) ? (int) $options['minWordLength'] : null,
			mode: $mode,
			includeScoreDetails: (bool) ($options['includeScoreDetails'] ?? false),
			allowedTypes: $allowedTypes,
		);
	}
}
