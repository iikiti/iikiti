<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ResponseHeaderResolver
{
	private const string CACHE_PREFIX = 'iikiti_response_headers_bundle_v1_';

	public function __construct(
		private EntityManagerInterface $em,
		private ResponseHeaderStore $store,
		private ResponseHeaderPolicy $policy,
		#[Autowire('%iikiti_default_application_id%')]
		private int $defaultApplicationId,
		private ?ProfilerTimer $timer = null,
		#[Autowire(service: 'cache.app')]
		private ?CacheItemPoolInterface $cache = null,
		private ?DatabaseCacheManager $databaseCache = null,
	) {
	}

	/** @return array{rules:array<string,array<string,mixed>>,siteMode:string,vary:list<string>} */
	public function resolve(Request $request, Response $response, bool $useCurrentSite = true): array
	{
		$run = fn (): array => $this->doResolve($request, $response, $useCurrentSite);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.security_headers.resolve', $run, 'security') :
			$run();
	}

	/** @return array{rules:array<string,array<string,mixed>>,siteMode:string,vary:list<string>} */
	private function doResolve(Request $request, Response $response, bool $useCurrentSite): array
	{
		$bundle = $this->resolvePolicyBundle($request, $useCurrentSite);
		$rules = $this->policy->resolveValidated($bundle['appRules'], $bundle['siteRules'], $request, $response);

		return ['rules' => $rules, 'siteMode' => $bundle['siteMode'], 'vary' => $bundle['vary']];
	}

	/** @return array{appRules:list<array<string,mixed>>,siteRules:list<array<string,mixed>>,siteMode:string,vary:list<string>} */
	private function resolvePolicyBundle(Request $request, bool $useCurrentSite): array
	{
		$currentSite = $useCurrentSite && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$cacheItem = null;
		if (null !== $this->cache && null !== $this->databaseCache && $this->databaseCache->isCachingEnabled([]) && (null === $currentSite || null !== $currentSite->getId())) {
			try {
				$scope = null !== $currentSite ?
					'site_id:'.$currentSite->getId() :
					'host:'.strtolower($request->getHost());
				$siteGen = $this->databaseCache->getGeneration(Site::class);
				$appGen = $this->databaseCache->getGeneration(Application::class);
				$propGen = $this->databaseCache->getGeneration(ObjectProperty::class);
				$key = self::CACHE_PREFIX.hash('sha256', sprintf(
					'%s|app:%d|s%d_a%d_p%d',
					$scope,
					$this->defaultApplicationId,
					$siteGen,
					$appGen,
					$propGen,
				));
				$cacheItem = $this->cache->getItem($key);
				if ($cacheItem->isHit()) {
					$cached = $cacheItem->get();
					if (is_array($cached) &&
						is_array($cached['appRules'] ?? null) &&
						is_array($cached['siteRules'] ?? null) &&
						is_string($cached['siteMode'] ?? null) &&
						is_array($cached['vary'] ?? null)) {
						/** @var array{appRules:list<array<string,mixed>>,siteRules:list<array<string,mixed>>,siteMode:string,vary:list<string>} $cached */
						return $cached;
					}
				}
			} catch (\Throwable) {
				$cacheItem = null;
			}
		}

		/** @var SiteRepository $sites */
		$sites = $this->em->getRepository(Site::class);
		$site = $currentSite;
		if (null === $site) {
			$matches = $sites->findByDomain($request->getHost());
			$site = array_last($matches);
		}
		$application = null === $site ? null : $sites->getApplicationBySite($site);
		if (null === $application && $this->defaultApplicationId > 0) {
			$application = $this->em->getRepository(Application::class)->findByIdWithProperties($this->defaultApplicationId);
			$site = null;
		}
		if (!$application instanceof Application) {
			throw new \RuntimeException('No application resolved for response headers; configure a valid IIKITI_DEFAULT_APPLICATION_ID.');
		}
		$mode = $site?->getConfiguration()->get('security_headers_mode');
		if (!is_string($mode) || !in_array($mode, ['default', 'forced_off', 'forced_on'], true)) {
			$mode = 'default';
		}
		$appRules = $this->store->getPolicy($application)['rules'];
		$siteRules = null === $site ? [] : $this->store->getPolicy($site)['rules'];
		$bundle = [
			'appRules' => $appRules,
			'siteRules' => $siteRules,
			'siteMode' => $mode,
			'vary' => self::varyForRules($appRules, $siteRules),
		];

		if (null !== $cacheItem) {
			try {
				$cacheItem->set($bundle);
				$cacheItem->expiresAfter($this->databaseCache->getBootstrapTtl());
				$this->cache->save($cacheItem);
			} catch (\Throwable) {
				// Best-effort cache write.
			}
		}

		return $bundle;
	}

	/**
	 * @param list<array<string,mixed>> $appRules
	 * @param list<array<string,mixed>> $siteRules
	 *
	 * @return list<string>
	 */
	public static function varyForRules(array $appRules, array $siteRules): array
	{
		$vary = [];
		$collect = static function (array $node) use (&$collect, &$vary): void {
			if (($node['field'] ?? null) === 'header' && is_string($node['name'] ?? null)) {
				$vary[$node['name']] = true;
			}
			foreach ($node as $value) {
				if (is_array($value)) {
					$collect($value);
				}
			}
		};
		$collect([$appRules, $siteRules]);

		return array_keys($vary);
	}
}
