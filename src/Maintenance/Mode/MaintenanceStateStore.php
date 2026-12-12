<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads and persists global (Application) and per-site (Site) maintenance policies
 * with generation-keyed cache.app caching and per-request memoization.
 */
final class MaintenanceStateStore implements ResetInterface
{
	public const string CONFIG_KEY = 'maintenance';
	private const string CACHE_PREFIX = 'iikiti_maintenance_policy_v1_';
	private const int CACHE_TTL_SECONDS = 300;

	/** @var array<string,MaintenancePolicy> */
	private array $memoized = [];

	/** @var array<string,?string> */
	private array $memoizedBrandNames = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ApplicationRepository $applications,
		private readonly SiteRepository $sites,
		#[Autowire('%iikiti_default_application_id%')]
		private readonly int $defaultApplicationId = 0,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
		#[Autowire(service: 'cache.app')]
		private readonly ?CacheItemPoolInterface $cache = null,
		private readonly ?DatabaseCacheManager $databaseCache = null,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	public function getGlobalPolicy(?Site $site = null): MaintenancePolicy
	{
		$cacheScope = null !== $site && null !== $site->getId() ? 'global:site:'.$site->getId() : 'global:default';
		if (isset($this->memoized[$cacheScope])) {
			return $this->memoized[$cacheScope];
		}

		$cached = $this->readFromCache($cacheScope);
		if (null !== $cached) {
			return $this->memoized[$cacheScope] = $cached;
		}

		$application = $this->resolveApplication($site);
		$policy = null !== $application ?
			$this->extractPolicy($application->getConfiguration()->getJson(), 'global') :
			MaintenancePolicy::normal();

		$this->writeToCache($cacheScope, $policy);

		return $this->memoized[$cacheScope] = $policy;
	}

	public function getGlobalBrandName(?Site $site = null): ?string
	{
		$cacheScope = null !== $site && null !== $site->getId() ? 'global:site:'.$site->getId() : 'global:default';
		if (array_key_exists($cacheScope, $this->memoizedBrandNames)) {
			return $this->memoizedBrandNames[$cacheScope];
		}
		$application = $this->resolveApplication($site);
		$rawName = $application?->getProperties()->get('name')?->getValue();

		return $this->memoizedBrandNames[$cacheScope] = (\is_string($rawName) && '' !== trim($rawName) ? trim($rawName) : null);
	}

	public function getSitePolicy(Site $site): MaintenancePolicy
	{
		$siteId = $site->getId();
		$cacheScope = null !== $siteId ? 'site:'.$siteId : 'site:transient';
		if (isset($this->memoized[$cacheScope])) {
			return $this->memoized[$cacheScope];
		}

		if (null !== $siteId) {
			$cached = $this->readFromCache($cacheScope);
			if (null !== $cached) {
				return $this->memoized[$cacheScope] = $cached;
			}
		}

		$policy = $this->extractPolicy($site->getConfiguration()->getJson(), 'site:'.($siteId ?? 'transient'));

		if (null !== $siteId) {
			$this->writeToCache($cacheScope, $policy);
		}

		return $this->memoized[$cacheScope] = $policy;
	}

	public function isGlobalWriteBlocked(): bool
	{
		try {
			return $this->getGlobalPolicy()->mode->blocksWrites();
		} catch (\Throwable $exception) {
			$this->logger?->error('Failed to check global maintenance state; failing closed for background runner: {error}', ['error' => $exception->getMessage()]);

			return true;
		}
	}

	public function saveGlobalPolicy(MaintenancePolicy $policy, ?Site $site = null): Application
	{
		$application = $this->resolveApplication($site);
		if (null === $application) {
			throw new \RuntimeException('No Application record found to persist global maintenance policy.');
		}

		$config = $application->getConfiguration();
		$config->set(self::CONFIG_KEY, $policy->toArray());
		$application->setConfiguration($config);

		$this->entityManager->persist($application);
		$this->entityManager->flush();
		$this->invalidateCaches();

		return $application;
	}

	public function saveSitePolicy(Site $site, MaintenancePolicy $policy): Site
	{
		$config = $site->getConfiguration();
		$config->set(self::CONFIG_KEY, $policy->toArray());
		$site->setConfiguration($config);

		$this->entityManager->persist($site);
		$this->entityManager->flush();
		$this->invalidateCaches();

		return $site;
	}

	public function resolveApplication(?Site $site = null): ?Application
	{
		if (null === $site && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
		}

		if (null !== $site) {
			$app = $this->sites->getApplicationBySite($site);
			if ($app instanceof Application) {
				return $app;
			}
		}

		if ($this->defaultApplicationId > 0) {
			$app = $this->applications->findByIdWithProperties($this->defaultApplicationId);
			if ($app instanceof Application) {
				return $app;
			}
		}

		return $this->applications->findFirstWithProperties();
	}

	#[\Override]
	public function reset(): void
	{
		$this->memoized = [];
		$this->memoizedBrandNames = [];
	}

	private function invalidateCaches(): void
	{
		$this->reset();
		$this->databaseCache?->bumpGeneration(Application::class);
		$this->databaseCache?->bumpGeneration(Site::class);
		$this->databaseCache?->bumpGeneration(ObjectProperty::class);
	}

	private function extractPolicy(mixed $configJson, string $scopeLabel): MaintenancePolicy
	{
		if (!\is_array($configJson) || !array_key_exists(self::CONFIG_KEY, $configJson) || null === $configJson[self::CONFIG_KEY]) {
			return MaintenancePolicy::normal();
		}

		$raw = $configJson[self::CONFIG_KEY];
		if (!\is_array($raw)) {
			$this->logger?->error('Malformed maintenance policy for {scope}; failing closed to maintenance mode.', ['scope' => $scopeLabel]);

			return MaintenancePolicy::failClosedMaintenance();
		}

		try {
			/** @var array<string,mixed> $raw */
			return MaintenancePolicy::fromStoredArray($raw, 'prod' === $this->environment);
		} catch (\Throwable $exception) {
			$this->logger?->error('Invalid maintenance policy for {scope}; failing closed to maintenance mode: {error}', [
				'scope' => $scopeLabel,
				'error' => $exception->getMessage(),
			]);

			return MaintenancePolicy::failClosedMaintenance();
		}
	}

	private function buildCacheKey(string $scope): ?string
	{
		if (null === $this->cache || null === $this->databaseCache || !$this->databaseCache->isCachingEnabled([])) {
			return null;
		}

		$appGen = $this->databaseCache->getGeneration(Application::class);
		$siteGen = $this->databaseCache->getGeneration(Site::class);
		$propGen = $this->databaseCache->getGeneration(ObjectProperty::class);

		return self::CACHE_PREFIX.hash('sha256', sprintf(
			'%s|app:%d|a%d_s%d_p%d',
			$scope,
			$this->defaultApplicationId,
			$appGen,
			$siteGen,
			$propGen,
		));
	}

	private function readFromCache(string $scope): ?MaintenancePolicy
	{
		$key = $this->buildCacheKey($scope);
		if (null === $key || null === $this->cache) {
			return null;
		}

		try {
			$item = $this->cache->getItem($key);
			if (!$item->isHit()) {
				return null;
			}
			$raw = $item->get();
			if (!\is_array($raw)) {
				return null;
			}

			/** @var array<string,mixed> $raw */
			return MaintenancePolicy::fromStoredArray($raw, 'prod' === $this->environment);
		} catch (\Throwable) {
			return null;
		}
	}

	private function writeToCache(string $scope, MaintenancePolicy $policy): void
	{
		$key = $this->buildCacheKey($scope);
		if (null === $key || null === $this->cache) {
			return;
		}

		try {
			$item = $this->cache->getItem($key);
			$item->set($policy->toArray());
			$item->expiresAfter(self::CACHE_TTL_SECONDS);
			$this->cache->save($item);
		} catch (\Throwable) {
			// Best-effort cache write; DB remains authoritative.
		}
	}
}
