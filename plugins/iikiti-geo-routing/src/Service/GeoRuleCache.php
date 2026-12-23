<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Service;

use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;
use iikiti\Extension\GeoRouting\Repository\GeoRoutingRuleRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Per-site compiled cache of enabled geo-routing rules with in-request
 * memoization and shared `cache.app` backing.
 */
final class GeoRuleCache implements ResetInterface
{
	private const int CACHE_TTL_SECONDS = 300;

	/**
	 * @var array<int, list<array{
	 *     id: int,
	 *     name: string,
	 *     priority: int,
	 *     matchCountries: list<string>,
	 *     matchRegions: list<string>,
	 *     matchContinents: list<string>,
	 *     matchEu: ?bool,
	 *     negateGeo: bool,
	 *     pathPattern: string,
	 *     pathMatchType: string,
	 *     actionType: string,
	 *     targetUrl: ?string,
	 *     statusCode: int,
	 *     suggestedLocale: ?string,
	 *     suggestedCurrency: ?string,
	 *     bannerMessage: ?string,
	 *     preserveQueryString: bool,
	 * }>>
	 */
	private array $memoized = [];

	public function __construct(
		#[Autowire(service: 'cache.app')]
		private readonly CacheInterface $cache,
		private readonly GeoRoutingRuleRepository $repository,
	) {
	}

	/**
	 * @return list<array{
	 *     id: int,
	 *     name: string,
	 *     priority: int,
	 *     matchCountries: list<string>,
	 *     matchRegions: list<string>,
	 *     matchContinents: list<string>,
	 *     matchEu: ?bool,
	 *     negateGeo: bool,
	 *     pathPattern: string,
	 *     pathMatchType: string,
	 *     actionType: string,
	 *     targetUrl: ?string,
	 *     statusCode: int,
	 *     suggestedLocale: ?string,
	 *     suggestedCurrency: ?string,
	 *     bannerMessage: ?string,
	 *     preserveQueryString: bool,
	 * }>
	 */
	public function getCompiledForSite(int $siteId): array
	{
		if (isset($this->memoized[$siteId])) {
			return $this->memoized[$siteId];
		}

		return $this->memoized[$siteId] = $this->cache->get($this->cacheKey($siteId), function (ItemInterface $item) use ($siteId): array {
			$item->expiresAfter(self::CACHE_TTL_SECONDS);

			return $this->compileForSite($siteId);
		});
	}

	public function hasServerRoutingRules(int $siteId): bool
	{
		foreach ($this->getCompiledForSite($siteId) as $rule) {
			if (GeoRoutingRule::ACTION_REDIRECT === $rule['actionType'] || GeoRoutingRule::ACTION_BLOCK === $rule['actionType']) {
				return true;
			}
		}

		return false;
	}

	public function invalidateSite(int $siteId): void
	{
		unset($this->memoized[$siteId]);
		$this->cache->delete($this->cacheKey($siteId));
	}

	public function reset(): void
	{
		$this->memoized = [];
	}

	/**
	 * @return list<array{
	 *     id: int,
	 *     name: string,
	 *     priority: int,
	 *     matchCountries: list<string>,
	 *     matchRegions: list<string>,
	 *     matchContinents: list<string>,
	 *     matchEu: ?bool,
	 *     negateGeo: bool,
	 *     pathPattern: string,
	 *     pathMatchType: string,
	 *     actionType: string,
	 *     targetUrl: ?string,
	 *     statusCode: int,
	 *     suggestedLocale: ?string,
	 *     suggestedCurrency: ?string,
	 *     bannerMessage: ?string,
	 *     preserveQueryString: bool,
	 * }>
	 */
	public function compileForSite(int $siteId): array
	{
		$compiled = [];
		foreach ($this->repository->findEnabledForSite($siteId) as $rule) {
			$id = $rule->getId();
			if (null === $id) {
				continue;
			}
			$compiled[] = [
				'id' => $id,
				'name' => $rule->getName(),
				'priority' => $rule->getPriority(),
				'matchCountries' => $rule->getMatchCountries(),
				'matchRegions' => $rule->getMatchRegions(),
				'matchContinents' => $rule->getMatchContinents(),
				'matchEu' => $rule->getMatchEu(),
				'negateGeo' => $rule->isNegateGeo(),
				'pathPattern' => $rule->getPathPattern(),
				'pathMatchType' => $rule->getPathMatchType(),
				'actionType' => $rule->getActionType(),
				'targetUrl' => $rule->getTargetUrl(),
				'statusCode' => $rule->getStatusCode(),
				'suggestedLocale' => $rule->getSuggestedLocale(),
				'suggestedCurrency' => $rule->getSuggestedCurrency(),
				'bannerMessage' => $rule->getBannerMessage(),
				'preserveQueryString' => $rule->isPreserveQueryString(),
			];
		}

		return $compiled;
	}

	private function cacheKey(int $siteId): string
	{
		return 'iikiti_geo_routing_rules_site_'.$siteId;
	}
}
