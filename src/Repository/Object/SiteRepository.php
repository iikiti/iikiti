<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * Repository for site entities.
 *
 * @template-extends ObjectRepository<Site>
 */
class SiteRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		private SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = Site::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	public function getApplicationRepository(): ApplicationRepository
	{
		/** @var ApplicationRepository $appRep */
		$appRep = $this->getEntityManager()->getRepository(Application::class);

		return $appRep;
	}

	public function getApplicationBySite(Site $site): ?Application
	{
		$applicationKey = $this->getDiscriminatorKey(Application::class);
		if (null === $applicationKey) {
			return null;
		}
		$applicationProperty = $site->getProperties()->get($applicationKey);
		$applicationId = $applicationProperty?->getValue();
		if (null === $applicationId || is_array($applicationId)) {
			return null;
		}

		return $this->getApplicationRepository()->findByIdWithProperties($applicationId);
	}

	public function getCurrent(): ?Site
	{
		return $this->siteRegistry::getCurrent();
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getMultifactorPreferences(): ?array
	{
		return $this->getCurrent()?->getMultifactorPreferences();
	}

	/**
	 * @param array<string,mixed> $preferences
	 */
	public function setMultifactorPreferences(array $preferences): void
	{
		$site = $this->getCurrent();
		if (null === $site) {
			throw new \Exception('No current site. Cannot set preferences.');
		}

		$site->setMultifactorPreferences($preferences);
	}

	/**
	 * @return array<Site>
	 */
	public function findByDomain(string $domain, ?int $appId = null): array
	{
		// Filter on alias `p` while eager-fetching the full property collection
		// via a distinct alias `all_props` so Site::$properties is never truncated
		// to only the `domain` property.
		$qb = $this->createQueryBuilder('o')->
			join(
				'o.properties',
				'p',
				Join::WITH,
				'p.name = :name AND JSONB_CONTAINS(p.value, :value) = true',
			)->
			leftJoin('o.properties', 'all_props')->
			addSelect('all_props')->
			setParameter('name', Site::DOMAIN_PROPERTY_KEY)->
			setParameter('value', json_encode($domain));

		return $this->_executeAndCache($qb, [
			'operation' => 'findByDomain',
			'domain' => $domain,
			'dependentClasses' => [ObjectProperty::class],
			'options' => ['cacheTTL' => $this->getBootstrapCacheTtl()],
		]);
	}

	/**
	 * Resolves the best-matching Site for `(host, pathInfo)` using longest
	 * `basePath` prefix matching.
	 */
	public function findByHostAndPath(string $host, string $pathInfo = '/'): ?Site
	{
		$sites = $this->findByDomain($host);

		return self::selectBestBasePathMatch($sites, $pathInfo);
	}

	/**
	 * @param array<Site> $sites
	 */
	public static function selectBestBasePathMatch(array $sites, string $pathInfo): ?Site
	{
		$best = null;
		$bestLength = -1;
		$normalizedPath = '' === $pathInfo ? '/' : $pathInfo;

		foreach ($sites as $site) {
			$basePath = $site->getBasePath();
			if ('' === $basePath) {
				if ($bestLength < 0) {
					$best = $site;
					$bestLength = 0;
				}
				continue;
			}

			if ($normalizedPath === $basePath || str_starts_with($normalizedPath, $basePath.'/')) {
				$length = strlen($basePath);
				if ($length > $bestLength) {
					$best = $site;
					$bestLength = $length;
				}
			}
		}

		return $best;
	}

	/**
	 * Eager-loads all Site entities with their properties to avoid N+1 queries.
	 *
	 * @return list<Site>
	 */
	public function findAllWithProperties(): array
	{
		/** @var list<Site> $result */
		$result = $this->createQueryBuilder('o')->
			leftJoin('o.properties', 'all_props')->
			addSelect('all_props')->
			getQuery()->
			getResult();

		return $result;
	}

	/**
	 * @return array<Site>
	 */
	public function findByApplication(int|Application|null $application = null): array
	{
		$applicationKey = $this->getDiscriminatorKey(Application::class);
		$applicationId = $application instanceof Application ? $application->getId() : $application;
		if (null === $applicationKey || null === $applicationId) {
			return [];
		}

		return $this->findByProperty($applicationKey, $applicationId);
	}

	/**
	 * @return array<Site>
	 */
	public function findByDomainAndApplication(string $domain, int $appId): array
	{
		$applicationKey = $this->getDiscriminatorKey(Application::class);
		if (null === $applicationKey) {
			return [];
		}

		return $this->findByProperty(
			[Site::DOMAIN_PROPERTY_KEY, $applicationKey],
			[$domain, $appId]
		);
	}
}
