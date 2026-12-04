<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use iikiti\Extension\Redirects\Dto\CompiledSiteRules;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Repository\RedirectRuleRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Caches pre-indexed per-site redirect rules for fast public request matching.
 */
final readonly class RedirectRuleCache
{
	private const CACHE_TTL_SECONDS = 3600;

	public function __construct(
		#[Autowire(service: 'cache.app')]
		private CacheInterface $cache,
		private RedirectRuleRepository $rules,
	) {
	}

	public function getForSite(int $siteId): CompiledSiteRules
	{
		return $this->cache->get($this->cacheKey($siteId), function (ItemInterface $item) use ($siteId): CompiledSiteRules {
			$item->expiresAfter(self::CACHE_TTL_SECONDS);

			return $this->compileForSite($siteId);
		});
	}

	public function invalidateSite(int $siteId): void
	{
		$this->cache->delete($this->cacheKey($siteId));
	}

	public function compileForSite(int $siteId): CompiledSiteRules
	{
		$enabledRules = $this->rules->findEnabledForSite($siteId);
		$exact = [];
		$prefix = [];
		$regex = [];

		foreach ($enabledRules as $rule) {
			$id = $rule->getId();
			if (null === $id) {
				continue;
			}

			$entry = [
				'id' => $id,
				'actionType' => $rule->getActionType(),
				'target' => $rule->getTargetUrl(),
				'targetRoute' => $rule->getTargetRoute(),
				'controllerParams' => $rule->getControllerParams(),
				'status' => $rule->getStatusCode(),
				'preserveQuery' => $rule->isPreserveQueryString(),
			];

			switch ($rule->getMatchType()) {
				case RedirectRule::MATCH_EXACT:
					$exact[$rule->getSourcePattern()] = $entry;
					break;
				case RedirectRule::MATCH_PREFIX:
					$prefix[] = [
						'id' => $id,
						'actionType' => $rule->getActionType(),
						'source' => $rule->getSourcePattern(),
						'target' => $rule->getTargetUrl(),
						'targetRoute' => $rule->getTargetRoute(),
						'controllerParams' => $rule->getControllerParams(),
						'status' => $rule->getStatusCode(),
						'preserveQuery' => $rule->isPreserveQueryString(),
						'priority' => $rule->getPriority(),
					];
					break;
				case RedirectRule::MATCH_REGEX:
					$regex[] = [
						'id' => $id,
						'actionType' => $rule->getActionType(),
						'pattern' => $rule->getSourcePattern(),
						'target' => $rule->getTargetUrl(),
						'targetRoute' => $rule->getTargetRoute(),
						'controllerParams' => $rule->getControllerParams(),
						'status' => $rule->getStatusCode(),
						'preserveQuery' => $rule->isPreserveQueryString(),
					];
					break;
			}
		}

		// Sort prefix rules by priority ASC, then longest source_pattern DESC, then id ASC.
		usort($prefix, static function (array $a, array $b): int {
			$byPriority = $a['priority'] <=> $b['priority'];
			if (0 !== $byPriority) {
				return $byPriority;
			}
			$byLength = strlen($b['source']) <=> strlen($a['source']);
			if (0 !== $byLength) {
				return $byLength;
			}

			return $a['id'] <=> $b['id'];
		});

		$cleanPrefix = array_map(
			static fn (array $p): array => [
				'id' => $p['id'],
				'actionType' => $p['actionType'],
				'source' => $p['source'],
				'target' => $p['target'],
				'targetRoute' => $p['targetRoute'],
				'controllerParams' => $p['controllerParams'],
				'status' => $p['status'],
				'preserveQuery' => $p['preserveQuery'],
			],
			$prefix,
		);

		return new CompiledSiteRules($exact, $cleanPrefix, $regex);
	}

	private function cacheKey(int $siteId): string
	{
		return sprintf('iikiti_redirects.rules.v2.site_%d', $siteId);
	}
}
