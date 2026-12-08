<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use Doctrine\ORM\AbstractQuery;
use iikiti\CMS\Cache\CachingStrategyInterface;
use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Cache\Strategy\DoctrineResultCacheStrategy;
use iikiti\CMS\Cache\Strategy\NoCacheStrategy;
use iikiti\CMS\Cache\StrategyMetadata;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Registry\SiteRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Coordinates query result caching for repositories and the API Platform
 * cache extension.
 *
 * Caching is delegated to the active {@see CachingStrategyInterface}, resolved
 * through {@see CachingStrategyRegistry}. Generations are tracked per entity
 * class so that cache keys change whenever an entity type is written,
 * invalidating previously cached results.
 */
class DatabaseCacheManager implements ResetInterface
{
	private const GENERATION_KEY_PREFIX = 'db_cache_generation_';
	private const CACHE_KEY_PREFIX = 'db_cache';

	private readonly NoCacheStrategy $fallbackStrategy;

	/** @var array<string,int> */
	private array $generationCache = [];

	public function __construct(
		#[Autowire(service: 'cache.database')]
		private readonly CacheItemPoolInterface $cachePool,
		private readonly CacheState $cacheState,
		private readonly CachingStrategyRegistry $strategyRegistry,
		#[Autowire('%iikiti_cache.default_ttl%')]
		private readonly int $defaultTTL = 300,
		private readonly ?PublishedContentContext $publishedContext = null,
		#[Autowire('%iikiti_cache.bootstrap_ttl%')]
		private readonly int $bootstrapTTL = 3600,
	) {
		$this->fallbackStrategy = new NoCacheStrategy();
	}

	public function getBootstrapTtl(): int
	{
		return max(1, $this->bootstrapTTL);
	}

	public function reset(): void
	{
		$this->generationCache = [];
	}

	/**
	 * @param array<string,mixed> $options
	 */
	public function isCachingEnabled(array $options): bool
	{
		if (null !== $this->publishedContext && ($this->publishedContext->isAsOf() || $this->publishedContext->isReleasePreview() || $this->publishedContext->isUserScoped())) {
			return false;
		}
		if (null !== ($options['publishedAt'] ?? null) || null !== ($options['accessibleTo'] ?? null)) {
			return false;
		}

		return $this->getStrategy()->isEnabled($options);
	}

	public function getStrategy(): CachingStrategyInterface
	{
		if (!$this->cacheState->isEnabled()) {
			return $this->resolve('none');
		}

		return $this->resolve($this->cacheState->getOverrideStrategy() ?? $this->strategyRegistry->getDefaultStrategy());
	}

	/**
	 * @param AbstractQuery<mixed,mixed> $query
	 * @param array<string,mixed>        $context
	 */
	public function decorateQuery(AbstractQuery $query, string $entityClass, array $context): void
	{
		$strategy = $this->getStrategy();
		if (!$strategy->isEnabled($context['options'] ?? [])) {
			return;
		}

		$cacheKey = $this->generateCacheKey(
			$entityClass,
			(string) ($context['operation'] ?? 'query'),
			$context
		);
		$strategy->decorateQuery($query, $cacheKey, $this->resolveTtl($context['options'] ?? []));
	}

	/**
	 * @param callable(): mixed   $callback
	 * @param array<string,mixed> $options
	 */
	public function cacheResult(string $entityClass, string $operation, callable $callback, array $options): mixed
	{
		$strategy = $this->getStrategy();
		if (!$strategy->isEnabled($options)) {
			return $callback();
		}

		$cacheKey = $this->generateCacheKey($entityClass, $operation, ['operation' => $operation, 'options' => $options]);

		return $strategy->cacheResult($cacheKey, $callback, $this->resolveTtl($options), [$entityClass]);
	}

	/**
	 * @param array<string,mixed> $context
	 */
	public function generateCacheKey(string $entityClass, string $operation, array $context): string
	{
		$siteId = $this->currentSiteId();
		$generation = $this->getGeneration($entityClass);
		$hashContext = $context;
		$dependentClasses = $hashContext['dependentClasses'] ?? null;
		unset($hashContext['options'], $hashContext['cache'], $hashContext['dependentClasses']);
		if (null !== $this->publishedContext) {
			$hashContext['_published_scope'] = $this->publishedContext->cacheDiscriminator();
			$hashContext['_access_scope'] = $this->publishedContext->getAccessScope();
		}
		if (is_array($dependentClasses) && [] !== $dependentClasses) {
			$depGenerations = [];
			foreach ($dependentClasses as $dependentClass) {
				if (is_string($dependentClass) && '' !== $dependentClass) {
					$depGenerations[$dependentClass] = $this->getGeneration($dependentClass);
				}
			}
			ksort($depGenerations);
			$hashContext['_dep_generations'] = $depGenerations;
		}
		$hash = hash('sha256', serialize($hashContext));
		$operation = preg_replace('/[^A-Za-z0-9_.-]/', '_', $operation) ?? 'query';

		return sprintf(
			'%s_v%d_%s_%s_%s_%d',
			self::CACHE_KEY_PREFIX,
			$generation,
			str_replace('\\', '_', $entityClass),
			$operation,
			$hash,
			$siteId
		);
	}

	public function invalidate(string $entityClass): void
	{
		$this->bumpGeneration($entityClass);
		$this->getStrategy()->invalidate($entityClass);
	}

	public function getGeneration(string $entityClass): int
	{
		if (isset($this->generationCache[$entityClass])) {
			return $this->generationCache[$entityClass];
		}

		$item = $this->cachePool->getItem(self::GENERATION_KEY_PREFIX.str_replace('\\', '_', $entityClass));
		if (!$item->isHit()) {
			try {
				$item->set(1);
				$this->cachePool->save($item);
			} catch (\Throwable) {
				// Best-effort persistence so read-only/mocked pools never break reads.
			}

			return $this->generationCache[$entityClass] = 1;
		}

		return $this->generationCache[$entityClass] = max(1, (int) $item->get());
	}

	public function bumpGeneration(string $entityClass): void
	{
		$item = $this->cachePool->getItem(
			self::GENERATION_KEY_PREFIX.str_replace('\\', '_', $entityClass)
		);
		$stored = $item->isHit() ? max(1, (int) $item->get()) : 1;
		$memoized = $this->generationCache[$entityClass] ?? 1;
		$next = max($stored + 1, $memoized + 1);
		$item->set($next);
		$this->cachePool->save($item);
		$this->generationCache[$entityClass] = $next;
	}

	/**
	 * @param array<string,mixed> $options
	 */
	public function resolveTtl(array $options): int
	{
		$ttl = $options['cacheTTL'] ?? null;

		return (is_int($ttl) && $ttl > 0) ? $ttl : $this->defaultTTL;
	}

	public function clear(): void
	{
		$this->generationCache = [];
		$this->cachePool->clear();
		$this->getStrategy()->clear();
	}

	/**
	 * @return array<int,StrategyMetadata>
	 */
	public function getAvailableStrategies(): array
	{
		return $this->strategyRegistry->getAvailableStrategies();
	}

	private function resolve(string $name): CachingStrategyInterface
	{
		$strategy = $this->strategyRegistry->getStrategy($name);
		if (null !== $strategy) {
			return $strategy;
		}

		return $this->strategyRegistry->getStrategy(DoctrineResultCacheStrategy::NAME) ?? $this->fallbackStrategy;
	}

	/**
	 * Current site identifier, or 0 when no site context is available
	 * (e.g. console commands or unit tests without a booted request).
	 */
	private function currentSiteId(): int
	{
		if (!SiteRegistry::isInitialized()) {
			return 0;
		}

		return SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
	}
}
