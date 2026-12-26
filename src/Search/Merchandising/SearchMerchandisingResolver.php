<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Merchandising;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Enum\SearchMerchandisingMatchType;
use iikiti\CMS\Search\Enum\SearchMerchandisingTargetAction;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves the active {@see SearchMerchandisingPlan} for a single query.
 *
 * Enforces fail-closed boundaries:
 * - Never applies to the system `admin` index, `includeAllSites`, or `includePrivateAssets`.
 * - Evaluates UTC schedules (`starts_at <= $now < ends_at`) in PHP at query time.
 * - Verifies banner DAM `imageAssetId` against the 4-part visibility predicate at query time.
 * - Validates banner `ctaUrl` via {@see UriHelper}.
 */
final class SearchMerchandisingResolver
{
	public const int MAX_PINS = 20;
	public const int MAX_BANNERS = 5;
	public const int MAX_HIDDEN = 100;
	public const int MAX_BOOSTS = 100;
	private const array SAFE_BANNER_IMAGE_MIMES = [
		'image/jpeg',
		'image/png',
		'image/webp',
		'image/gif',
		'image/avif',
	];

	public function __construct(
		private readonly SearchMerchandisingCache $cache,
		private readonly SearchQueryRewriter $rewriter,
		#[Autowire(service: 'doctrine.dbal.default_connection')]
		private readonly Connection $connection,
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
		private readonly ProfilerTimer $profilerTimer = new ProfilerTimer(),
		#[Autowire('%kernel.environment%')]
		private readonly string $appEnv = 'prod',
	) {
	}

	public function resolve(
		SearchIndex $index,
		SearchParams $params,
		string $query,
		?\DateTimeImmutable $now = null,
	): ?SearchMerchandisingPlan {
		if (!$this->isEligible($index, $params)) {
			return null;
		}

		$siteId = (int) $params->assetSiteId;
		$indexSlug = $index->getSlug();

		return $this->profilerTimer->measure(
			'iikiti.search.merchandising',
			function () use ($siteId, $indexSlug, $params, $query, $now): ?SearchMerchandisingPlan {
				$raw = $this->cache->getRawDefinitions($siteId, $indexSlug);
				if ([] === $raw['synonyms'] && [] === $raw['rules']) {
					return null;
				}

				$rewrite = $this->rewriter->rewrite($query, $raw['synonyms'], $params->queryType);
				$evalTime = $params->merchandisingPreviewAt ?? $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
				$evalTimeUtc = $evalTime->setTimezone(new \DateTimeZone('UTC'));

				$normalizedOriginal = $this->rewriter->normalizeTerm($rewrite['originalQuery']);
				$normalizedEffective = $this->rewriter->normalizeTerm($rewrite['effectiveQuery']);

				$pinsByObject = [];
				$pinsByPosition = [];
				$hiddenByObject = [];
				$boostMultipliers = [];
				$decidedObjects = [];
				$rawBanners = [];
				$matchedRules = [];

				foreach ($raw['rules'] as $rule) {
					if (!$this->isWithinSchedule($rule, $evalTimeUtc)) {
						continue;
					}

					if (!$this->matchesRule($rule, $normalizedOriginal, $normalizedEffective)) {
						continue;
					}

					$ruleId = isset($rule['id']) ? (int) $rule['id'] : 0;
					$rulePriority = isset($rule['priority']) ? (int) $rule['priority'] : 100;
					$ruleName = is_string($rule['name'] ?? null) ? $rule['name'] : '';
					$matchType = is_string($rule['matchType'] ?? null) ? $rule['matchType'] : '';
					$pattern = is_string($rule['queryPattern'] ?? null) ? $rule['queryPattern'] : '';

					$matchedRules[] = [
						'id' => $ruleId,
						'name' => $ruleName,
						'priority' => $rulePriority,
						'matchType' => $matchType,
						'queryPattern' => $pattern,
					];

					$targets = is_array($rule['targets'] ?? null) ? $rule['targets'] : [];
					foreach ($targets as $target) {
						$objectType = strtolower(trim((string) ($target['objectType'] ?? '')));
						$objectId = (int) ($target['objectId'] ?? 0);
						$action = (string) ($target['action'] ?? '');
						if ('' === $objectType || $objectId <= 0 || in_array($objectType, SearchService::SENSITIVE_DENIED_TYPES, true)) {
							continue;
						}

						$objKey = $objectType.':'.$objectId;
						// Highest-priority rule wins for each object.
						if (isset($decidedObjects[$objKey])) {
							continue;
						}

						if (SearchMerchandisingTargetAction::Pin->value === $action) {
							$position = (int) ($target['position'] ?? 0);
							if ($position < 1 || $position > 50 || isset($pinsByPosition[$position]) || count($pinsByObject) >= self::MAX_PINS) {
								continue;
							}
							$decidedObjects[$objKey] = true;
							$pinsByPosition[$position] = true;
							$pinsByObject[$objKey] = [
								'position' => $position,
								'objectType' => $objectType,
								'objectId' => $objectId,
								'ruleId' => $ruleId,
								'rulePriority' => $rulePriority,
							];
						} elseif (SearchMerchandisingTargetAction::Hide->value === $action) {
							if (count($hiddenByObject) >= self::MAX_HIDDEN) {
								continue;
							}
							$decidedObjects[$objKey] = true;
							$hiddenByObject[$objKey] = [
								'objectType' => $objectType,
								'objectId' => $objectId,
							];
						} elseif (SearchMerchandisingTargetAction::Boost->value === $action || SearchMerchandisingTargetAction::Demote->value === $action) {
							if (count($boostMultipliers) >= self::MAX_BOOSTS) {
								continue;
							}
							$weight = isset($target['weight']) ? (float) $target['weight'] : 1.0;
							$clamped = max(0.05, min(10.0, $weight));
							$decidedObjects[$objKey] = true;
							$boostMultipliers[$objKey] = $clamped;
						}
					}

					$bannerConfig = $rule['bannerConfig'] ?? null;
					if (is_array($bannerConfig) && count($rawBanners) < self::MAX_BANNERS) {
						$sanitized = $this->sanitizeBannerConfig($bannerConfig, $ruleId);
						if (null !== $sanitized) {
							$rawBanners[] = $sanitized;
						}
					}
				}

				$pins = array_values($pinsByObject);
				usort($pins, static function (array $a, array $b): int {
					$cmp = $a['position'] <=> $b['position'];
					if (0 !== $cmp) {
						return $cmp;
					}
					$cmp = $a['rulePriority'] <=> $b['rulePriority'];

					return 0 !== $cmp ? $cmp : ($a['ruleId'] <=> $b['ruleId']);
				});

				$banners = $this->resolveBannerImages($rawBanners, $params, $siteId);

				$plan = new SearchMerchandisingPlan(
					originalQuery: $rewrite['originalQuery'],
					effectiveQuery: $rewrite['effectiveQuery'],
					queryRewritten: $rewrite['queryRewritten'],
					appliedRewrites: $rewrite['appliedRewrites'],
					synonymTokenGroups: $rewrite['synonymTokenGroups'],
					semanticQuery: $rewrite['semanticQuery'],
					pins: $pins,
					hiddenTargets: array_values($hiddenByObject),
					boostMultipliers: $boostMultipliers,
					banners: $banners,
					matchedRules: $matchedRules,
				);

				return $plan->hasActiveEffects() || [] !== $matchedRules ? $plan : null;
			},
			'search',
		);
	}

	private function isEligible(SearchIndex $index, SearchParams $params): bool
	{
		if (!$params->applyMerchandising) {
			return false;
		}
		if (SearchIndexType::Admin === $index->getType()) {
			return false;
		}
		if ('admin' === strtolower($index->getSlug())) {
			return false;
		}
		if ($params->includeAllSites || $params->includePrivateAssets) {
			return false;
		}
		if (null === $params->assetSiteId || (int) $params->assetSiteId <= 0) {
			return false;
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	private function isWithinSchedule(array $rule, \DateTimeImmutable $evalTimeUtc): bool
	{
		$startsAt = $rule['startsAt'] ?? null;
		if (is_string($startsAt) && '' !== $startsAt) {
			try {
				$start = new \DateTimeImmutable($startsAt, new \DateTimeZone('UTC'));
				if ($evalTimeUtc < $start) {
					return false;
				}
			} catch (\Throwable) {
				return false;
			}
		}

		$endsAt = $rule['endsAt'] ?? null;
		if (is_string($endsAt) && '' !== $endsAt) {
			try {
				$end = new \DateTimeImmutable($endsAt, new \DateTimeZone('UTC'));
				if ($evalTimeUtc >= $end) {
					return false;
				}
			} catch (\Throwable) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	private function matchesRule(array $rule, string $normalizedOriginal, string $normalizedEffective): bool
	{
		$matchType = is_string($rule['matchType'] ?? null) ? $rule['matchType'] : '';
		$pattern = is_string($rule['queryPattern'] ?? null) ? $rule['queryPattern'] : '';

		if (SearchMerchandisingMatchType::AllQueries->value === $matchType) {
			return true;
		}

		$candidates = $normalizedOriginal === $normalizedEffective
			? [$normalizedEffective]
			: [$normalizedEffective, $normalizedOriginal];

		if (SearchMerchandisingMatchType::Regex->value === $matchType) {
			if ('' === $pattern || mb_strlen($pattern) > SearchMerchandisingRule::MAX_REGEX_LENGTH) {
				return false;
			}
			// Reject backreferences and recursive subpatterns to limit ReDoS risk.
			if (1 === preg_match('/\\\\[1-9]|\(\?(?:R|0|&|\+|-)/', $pattern)) {
				return false;
			}
			$escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\//', '$1\/', $pattern);
			if (!is_string($escaped)) {
				return false;
			}
			$delimited = '/'.$escaped.'/iu';
			$prevBacktrack = ini_get('pcre.backtrack_limit');
			$prevRecursion = ini_get('pcre.recursion_limit');
			ini_set('pcre.backtrack_limit', '10000');
			ini_set('pcre.recursion_limit', '100');
			try {
				foreach ($candidates as $candidate) {
					$matched = @preg_match($delimited, $candidate);
					if (PREG_NO_ERROR !== preg_last_error()) {
						return false;
					}
					if (1 === $matched) {
						return true;
					}
				}
			} finally {
				if (false !== $prevBacktrack) {
					ini_set('pcre.backtrack_limit', $prevBacktrack);
				}
				if (false !== $prevRecursion) {
					ini_set('pcre.recursion_limit', $prevRecursion);
				}
			}

			return false;
		}

		$normalizedPattern = $this->rewriter->normalizeTerm($pattern);
		if ('' === $normalizedPattern) {
			return false;
		}

		foreach ($candidates as $candidate) {
			$isMatch = match ($matchType) {
				SearchMerchandisingMatchType::Exact->value => $candidate === $normalizedPattern,
				SearchMerchandisingMatchType::Contains->value => str_contains($candidate, $normalizedPattern),
				SearchMerchandisingMatchType::StartsWith->value => str_starts_with($candidate, $normalizedPattern),
				default => false,
			};
			if ($isMatch) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $config
	 *
	 * @return array<string, mixed>|null
	 */
	private function sanitizeBannerConfig(array $config, int $ruleId): ?array
	{
		$title = is_string($config['title'] ?? null) ? trim($config['title']) : '';
		if ('' === $title) {
			return null;
		}

		$ctaUrl = null;
		if (isset($config['ctaUrl']) && is_string($config['ctaUrl']) && '' !== trim($config['ctaUrl'])) {
			$rawUrl = trim($config['ctaUrl']);
			if (UriHelper::isSafeInternalPath($rawUrl)) {
				$ctaUrl = $rawUrl;
			} else {
				$allowedSchemes = 'prod' === $this->appEnv ? ['https'] : ['http', 'https'];
				$sanitized = UriHelper::sanitizeWebUrl($rawUrl, allowedSchemes: $allowedSchemes, allowRootRelative: false);
				if (null !== $sanitized) {
					$ctaUrl = $sanitized;
				}
			}
		}

		$imageAssetId = null;
		if (isset($config['imageAssetId']) && is_numeric($config['imageAssetId']) && (int) $config['imageAssetId'] > 0) {
			$imageAssetId = (int) $config['imageAssetId'];
		}

		$placement = is_string($config['placement'] ?? null) && in_array($config['placement'], ['top', 'sidebar', 'inline'], true)
			? $config['placement']
			: 'top';
		$variant = is_string($config['variant'] ?? null) && in_array($config['variant'], ['info', 'promo', 'accent', 'warning'], true)
			? $config['variant']
			: 'promo';

		$banner = [
			'ruleId' => $ruleId,
			'title' => mb_substr(strip_tags($title), 0, 200),
			'placement' => $placement,
			'variant' => $variant,
		];

		if (isset($config['body']) && is_string($config['body']) && '' !== trim($config['body'])) {
			$banner['body'] = mb_substr(strip_tags(trim($config['body'])), 0, 1000);
		}
		if (null !== $ctaUrl) {
			$banner['ctaUrl'] = $ctaUrl;
			$ctaLabel = is_string($config['ctaLabel'] ?? null) ? trim(strip_tags($config['ctaLabel'])) : '';
			$banner['ctaLabel'] = '' !== $ctaLabel ? mb_substr($ctaLabel, 0, 80) : 'Learn more';
		}
		if (null !== $imageAssetId) {
			$banner['_imageAssetId'] = $imageAssetId;
		}

		return $banner;
	}

	/**
	 * Verify every banner `imageAssetId` against the exact 4-part DAM visibility
	 * predicate (site grant + public visibility + make_private expiry + folder
	 * section_effective_access). Fails closed by omitting the image URL.
	 *
	 * @param list<array<string, mixed>> $banners
	 *
	 * @return list<array<string, mixed>>
	 */
	private function resolveBannerImages(array $banners, SearchParams $params, int $siteId): array
	{
		$assetIds = [];
		foreach ($banners as $banner) {
			if (isset($banner['_imageAssetId']) && is_int($banner['_imageAssetId'])) {
				$assetIds[] = $banner['_imageAssetId'];
			}
		}
		$assetIds = array_values(array_unique($assetIds));

		$visibleAssets = [];
		if ([] !== $assetIds) {
			$visibleAssets = $this->fetchVisibleAssetTokens($assetIds, $params, $siteId);
		}

		$resolved = [];
		foreach ($banners as $banner) {
			$assetId = $banner['_imageAssetId'] ?? null;
			unset($banner['_imageAssetId']);

			if (is_int($assetId) && isset($visibleAssets[$assetId])) {
				$token = $visibleAssets[$assetId];
				if (1 === preg_match('/^[a-f0-9]{64}$/', $token)) {
					$banner['imageAssetId'] = $assetId;
					$banner['imageUrl'] = '/assets/'.$token;
				}
			}

			$resolved[] = $banner;
		}

		return $resolved;
	}

	/**
	 * @param list<int> $assetIds
	 *
	 * @return array<int, string> assetId => public_token
	 */
	private function fetchVisibleAssetTokens(array $assetIds, SearchParams $params, int $siteId): array
	{
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->schema);
		$evalTime = $params->merchandisingPreviewAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$nowIso = $evalTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$boundParams = [
			'asset_site_id' => $siteId,
			'asset_now' => $nowIso,
		];
		$idPlaceholders = [];
		foreach ($assetIds as $i => $id) {
			$k = 'banner_aid_'.$i;
			$idPlaceholders[] = ':'.$k;
			$boundParams[$k] = $id;
		}
		$mimePlaceholders = [];
		foreach (self::SAFE_BANNER_IMAGE_MIMES as $i => $mime) {
			$k = 'banner_mime_'.$i;
			$mimePlaceholders[] = ':'.$k;
			$boundParams[$k] = $mime;
		}

		$folderAccessSql = 'TRUE';
		if ($params->applySectionAccess && !$params->viewerIsSiteAdmin) {
			$boundParams['sec_viewer_auth'] = $params->viewerAuthenticated;
			$viewerGroupMatchSql = 'FALSE';
			if ($params->viewerAuthenticated && [] !== $params->viewerGroupIds) {
				$vgPlaceholders = [];
				foreach ($params->viewerGroupIds as $i => $gid) {
					$k = 'banner_vg_'.$i;
					$vgPlaceholders[] = ':'.$k;
					$boundParams[$k] = $gid;
				}
				$viewerGroupMatchSql = sprintf(
					'EXISTS (SELECT 1 FROM %ssection_effective_access_groups seag WHERE seag.object_id = sea.object_id AND seag.group_id IN (%s))',
					$prefix,
					implode(', ', $vgPlaceholders),
				);
			}

			$siteDefaultAllows = 'public' === $params->siteDefaultAccessMode
				|| ('authenticated' === $params->siteDefaultAccessMode && $params->viewerAuthenticated)
				|| ('restricted' === $params->siteDefaultAccessMode && $params->viewerAuthenticated && [] !== array_intersect($params->viewerGroupIds, $params->siteDefaultGroupIds));
			$siteDefaultSql = $siteDefaultAllows ? 'TRUE' : 'FALSE';

			$folderAccessSql = sprintf(
				"COALESCE((SELECT CASE WHEN sea.effective_mode = 'public' THEN TRUE WHEN sea.effective_mode = 'authenticated' THEN :sec_viewer_auth WHEN sea.effective_mode = 'restricted' THEN (:sec_viewer_auth AND %s) ELSE %s END FROM %ssection_effective_access sea WHERE sea.object_id = ao.asset_folder_id), %s)",
				$viewerGroupMatchSql,
				$siteDefaultSql,
				$prefix,
				$siteDefaultSql,
			);
		}

		$sql = sprintf(
			"SELECT ao.id, ao.asset_public_token ".
			"FROM %sobject_lookup ao ".
			"INNER JOIN %sdigital_asset_site_grants site_grant ON site_grant.asset_id = ao.id ".
			"WHERE ao.id IN (%s) ".
			"AND lower(ao.type) = 'uploadeddigitalasset' ".
			"AND lower(ao.asset_mime_type) IN (%s) ".
			"AND site_grant.site_id = :asset_site_id ".
			"AND ao.asset_visibility = 'public' ".
			"AND NOT (ao.asset_expires_at IS NOT NULL AND ao.asset_expires_at <= :asset_now AND ao.asset_expiry_action = 'make_private') ".
			"AND ao.asset_public_token IS NOT NULL ".
			"AND %s",
			$prefix,
			$prefix,
			implode(', ', $idPlaceholders),
			implode(', ', $mimePlaceholders),
			$folderAccessSql,
		);

		try {
			$rows = $this->executeInSavepoint(
				$this->connection,
				fn (Connection $conn): array => $conn->executeQuery(
					$sql,
					$boundParams,
					$this->sqlHelper->resolveParameterTypes($boundParams),
				)->fetchAllAssociative(),
			);
		} catch (\Throwable) {
			return [];
		}

		$tokens = [];
		foreach ($rows as $row) {
			if (isset($row['id'], $row['asset_public_token']) && is_string($row['asset_public_token']) && '' !== $row['asset_public_token']) {
				$tokens[(int) $row['id']] = $row['asset_public_token'];
			}
		}

		return $tokens;
	}

	/**
	 * @template T
	 *
	 * @param callable(Connection):T $callback
	 *
	 * @return T
	 */
	private function executeInSavepoint(Connection $connection, callable $callback): mixed
	{
		if (!$connection->isTransactionActive()) {
			return $callback($connection);
		}

		$savepoint = 'iikiti_merch_banner_sp';
		$connection->executeStatement('SAVEPOINT '.$savepoint);
		try {
			$result = $callback($connection);
			$connection->executeStatement('RELEASE SAVEPOINT '.$savepoint);

			return $result;
		} catch (\Throwable $e) {
			try {
				$connection->executeStatement('ROLLBACK TO SAVEPOINT '.$savepoint);
				$connection->executeStatement('RELEASE SAVEPOINT '.$savepoint);
			} catch (\Throwable) {
			}
			throw $e;
		}
	}
}
