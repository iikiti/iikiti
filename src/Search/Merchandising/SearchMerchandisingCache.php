<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Merchandising;

use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Entity\SearchSynonym;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;
use iikiti\CMS\Search\Repository\SearchSynonymRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Per-site + index-slug cache for raw merchandising rules and synonym definitions.
 *
 * Uses DatabaseCacheManager generations for race-safe invalidation across workers.
 * Intentionally caches ONLY raw definitions (never schedule-filtered subsets or
 * pre-resolved banner image URLs) so schedule windows and DAM visibility/expiry
 * take effect immediately on every query.
 */
final class SearchMerchandisingCache implements ResetInterface
{
	private const int TTL_SECONDS = 300;
	private const string KEY_PREFIX = 'iikiti.search.merchandising.raw.';

	/** @var array<string, array{synonyms: list<array<string, mixed>>, rules: list<array<string, mixed>>}> */
	private array $memo = [];

	public function __construct(
		private readonly SearchSynonymRepository $synonymRepository,
		private readonly SearchMerchandisingRuleRepository $ruleRepository,
		private readonly DatabaseCacheManager $cacheManager,
		#[Autowire(service: 'cache.app')]
		private readonly CacheItemPoolInterface $appCache,
	) {
	}

	/**
	 * @return array{synonyms: list<array<string, mixed>>, rules: list<array<string, mixed>>}
	 */
	public function getRawDefinitions(int $siteId, string $indexSlug): array
	{
		$normalizedSlug = strtolower(trim($indexSlug));
		$ruleGen = $this->cacheManager->getGeneration(SearchMerchandisingRule::class);
		$synGen = $this->cacheManager->getGeneration(SearchSynonym::class);
		$memoKey = sprintf('%d:%s:%d:%d', $siteId, $normalizedSlug, $ruleGen, $synGen);

		if (isset($this->memo[$memoKey])) {
			return $this->memo[$memoKey];
		}

		$cacheKey = self::KEY_PREFIX.hash('sha256', $memoKey);
		$item = $this->appCache->getItem($cacheKey);
		if ($item->isHit()) {
			$cached = $item->get();
			if (is_array($cached) && isset($cached['synonyms'], $cached['rules']) && is_array($cached['synonyms']) && is_array($cached['rules'])) {
				/** @var array{synonyms: list<array<string, mixed>>, rules: list<array<string, mixed>>} $cached */
				return $this->memo[$memoKey] = $cached;
			}
		}

		$payload = [
			'synonyms' => $this->loadRawSynonyms($siteId, $normalizedSlug),
			'rules' => $this->loadRawRules($siteId, $normalizedSlug),
		];

		$item->set($payload);
		$item->expiresAfter(self::TTL_SECONDS);
		$this->appCache->save($item);

		return $this->memo[$memoKey] = $payload;
	}

	public function invalidateSynonyms(): void
	{
		$this->memo = [];
		$this->cacheManager->bumpGeneration(SearchSynonym::class);
	}

	public function invalidateRules(): void
	{
		$this->memo = [];
		$this->cacheManager->bumpGeneration(SearchMerchandisingRule::class);
	}

	public function reset(): void
	{
		$this->memo = [];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function loadRawSynonyms(int $siteId, string $indexSlug): array
	{
		$rows = [];
		foreach ($this->synonymRepository->findEnabledForSiteAndIndex($siteId, $indexSlug) as $synonym) {
			$rows[] = [
				'id' => (int) ($synonym->getId() ?? 0),
				'siteId' => $synonym->getSiteId(),
				'indexSlug' => $synonym->getIndexSlug(),
				'type' => $synonym->getType()->value,
				'sourceTerm' => $synonym->getSourceTerm(),
				'terms' => $synonym->getTerms(),
			];
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function loadRawRules(int $siteId, string $indexSlug): array
	{
		$rows = [];
		foreach ($this->ruleRepository->findEnabledForSiteAndIndex($siteId, $indexSlug) as $rule) {
			$targets = [];
			foreach ($rule->getTargets() as $target) {
				$targets[] = [
					'id' => (int) ($target->getId() ?? 0),
					'action' => $target->getAction()->value,
					'objectType' => $target->getObjectType(),
					'objectId' => $target->getObjectId(),
					'position' => $target->getPosition(),
					'weight' => $target->getWeight(),
				];
			}

			$rows[] = [
				'id' => (int) ($rule->getId() ?? 0),
				'siteId' => $rule->getSiteId(),
				'indexSlug' => $rule->getIndexSlug(),
				'name' => $rule->getName(),
				'priority' => $rule->getPriority(),
				'matchType' => $rule->getMatchType()->value,
				'queryPattern' => $rule->getQueryPattern(),
				'startsAt' => $rule->getStartsAt()?->format('Y-m-d\TH:i:sP'),
				'endsAt' => $rule->getEndsAt()?->format('Y-m-d\TH:i:sP'),
				'bannerConfig' => $rule->getBannerConfig(),
				'targets' => $targets,
			];
		}

		return $rows;
	}
}
