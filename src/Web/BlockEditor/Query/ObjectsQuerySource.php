<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Entity\UnknownDbObject;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Default query source: objects in the current site, filtered by whitelisted
 * columns and object type. All conditions are parameterized — users cannot inject SQL.
 */
final class ObjectsQuerySource implements QuerySourceInterface
{
	public function __construct(
		private readonly EntityManagerInterface $em,
		#[Autowire(service: 'cache.database')]
		private readonly CacheItemPoolInterface $cache,
		private readonly ?DatabaseCacheManager $cacheManager = null,
		private readonly ?LocalizedPropertyIndexQuery $localizedQueries = null,
		private readonly ?PublishedContentContext $publishedContext = null,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
		private readonly ?IntranetPrincipalResolver $principalResolver = null,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
	) {
	}

	public function getName(): string
	{
		return 'objects';
	}

	#[\Override]
	public function execute(QueryDefinition $definition, ?int $siteId): array
	{
		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$viewer = $this->principalResolver?->resolveAuthenticatedUser();
		$isIntranetSite = IntranetSiteConfig::fromSite($currentSite)->isIntranetMode();

		if (
			null !== $viewer ||
			$isIntranetSite ||
			(null !== $this->publishedContext && ($this->publishedContext->isAsOf() || $this->publishedContext->isUserScoped()))
		) {
			return $this->filterBySectionAccess($this->runQuery($definition, $siteId), $viewer, $currentSite);
		}

		$cacheKey = 'iikiti_query_'.md5(serialize([
			$definition->getSource(),
			$definition->getObjectType(),
			$definition->getFilters(),
			$definition->getOrderBy(),
			$definition->getLimit(),
			$siteId,
			$this->publishedContext?->cacheDiscriminator() ?? 'unfiltered',
			$this->localizedQueries?->cacheKey() ?? '',
			$this->cacheManager?->getGeneration(DbObject::class) ?? 1,
			$this->cacheManager?->getGeneration(ObjectProperty::class) ?? 1,
		]));

		$item = $this->cache->getItem($cacheKey);
		if ($item->isHit()) {
			$cached = $item->get();

			return is_array($cached) ? array_values($cached) : [];
		}

		$results = $this->filterBySectionAccess($this->runQuery($definition, $siteId), null, $currentSite);
		$item->set($results);
		$item->expiresAfter(300);
		$this->cache->save($item);

		return $results;
	}

	/**
	 * @param list<DbObject> $objects
	 *
	 * @return list<DbObject>
	 */
	private function filterBySectionAccess(array $objects, ?\iikiti\CMS\Entity\Object\User $viewer, ?\iikiti\CMS\Entity\Object\Site $site): array
	{
		if (null === $this->sectionAccessEvaluator || [] === $objects) {
			return $objects;
		}

		$filtered = [];
		foreach ($objects as $obj) {
			if (SectionAccessDecision::ALLOW !== $this->sectionAccessEvaluator->evaluate($viewer, $obj, $site)) {
				continue;
			}
			$filtered[] = $obj;
		}

		return $filtered;
	}

	/**
	 * @return list<DbObject>
	 */
	private function runQuery(QueryDefinition $definition, ?int $siteId): array
	{
		$localized = $this->localizedQueries?->execute($definition, $siteId);
		if (null !== $localized) {
			return $localized;
		}

		$qb = $this->em->createQueryBuilder()->select('o');
		if (str_starts_with($definition->getObjectType(), 'ct_')) {
			$qb->from(\iikiti\CMS\Entity\Object\CustomContentEntry::class, 'o')->
				andWhere('o.contentTypeSlug = :ctSlug')->
				setParameter('ctSlug', substr($definition->getObjectType(), 3));
		} else {
			$qb->from(DbObject::class, 'o');
		}

		// Property columns require joins on object_properties (whitelisted only).
		$propertyJoins = [];
		$joined = [];
		foreach ($definition->getFilters() as $filter) {
			if (isset(QueryDefinition::COLUMN_MAP[$filter['field']]) && str_ends_with(
				QueryDefinition::COLUMN_MAP[$filter['field']],
				'Prop.value'
			)) {
				$alias = $this->aliasFor($filter['field']);
				if (!isset($joined[$alias])) {
					$joined[$alias] = true;
					$qb->leftJoin('o.properties', $alias, null, $alias.'.name = :name'.$alias.' AND '.$alias.'.secret = false')->
						setParameter('name'.$alias, $filter['field']);
					$propertyJoins[$alias] = $filter['field'];
				}
			}
		}

		// Object type filter. `type` is the Doctrine discriminator, not a mapped
		// field, so it cannot be referenced in DQL; INSTANCE OF is the supported form.
		$objType = $definition->getObjectType();
		if ('' !== $objType && !str_starts_with($objType, 'ct_')) {
			$qb->andWhere('o INSTANCE OF :objectType')->
				setParameter('objectType', $objType);
		}

		// Site scoping (always applied).
		if (null !== $siteId) {
			$qb->andWhere('o.site = :site')->
				setParameter('site', $siteId);
		}

		// Pre-LIMIT section access filter for Page queries so restricted pages
		// do not truncate LIMIT N results or cause per-row N+1 checks.
		if ('page' === strtolower($objType) && null !== $this->sectionAccessEvaluator) {
			$currentSite = SiteRegistry::hasCurrent() ?
				SiteRegistry::getCurrent() :
				(null !== $siteId && $siteId > 0 ? $this->em->find(\iikiti\CMS\Entity\Object\Site::class, $siteId) : null);
			$viewer = $this->principalResolver?->resolveAuthenticatedUser();
			$accessFilter = $this->sectionAccessEvaluator->getPageAccessFilterForDql(
				$viewer,
				$currentSite instanceof \iikiti\CMS\Entity\Object\Site ? $currentSite : null,
				$siteId,
			);
			if ('allow_list' === $accessFilter['mode']) {
				if ([] === $accessFilter['ids']) {
					return [];
				}
				$qb->andWhere('o.id IN (:iikiti_sec_allowed)')->
					setParameter('iikiti_sec_allowed', $accessFilter['ids']);
			} elseif ('deny_list' === $accessFilter['mode'] && [] !== $accessFilter['ids']) {
				$qb->andWhere('o.id NOT IN (:iikiti_sec_denied)')->
					setParameter('iikiti_sec_denied', $accessFilter['ids']);
			}
		}

		// Whitelisted column + taxonomy filters.
		$param = 0;
		foreach ($definition->getFilters() as $filter) {
			if (str_starts_with($filter['field'], 'taxonomy:')) {
				$taxIds = $this->resolveTaxonomyMatchingObjectIds($filter, $siteId);
				$isNegated = in_array($filter['op'], ['ne', 'not_in'], true);
				if ($isNegated) {
					if ([] !== $taxIds) {
						$placeholder = 'taxIds'.$param++;
						$qb->andWhere('o.id NOT IN (:'.$placeholder.')')->setParameter($placeholder, $taxIds);
					}
					continue;
				}
				if ([] === $taxIds) {
					return [];
				}
				$placeholder = 'taxIds'.$param++;
				$qb->andWhere('o.id IN (:'.$placeholder.')')->setParameter($placeholder, $taxIds);
				continue;
			}
			$dql = QueryDefinition::COLUMN_MAP[$filter['field']] ?? null;
			if (null === $dql) {
				continue; // ignore unknown columns
			}
			$placeholder = 'param'.$param++;
			$qb->andWhere($this->applyOperator($dql, $filter['op'], $placeholder))->
				setParameter($placeholder, $this->castValue($filter['op'], $filter['value']));
		}

		foreach ($definition->getOrderBy() as $order) {
			$dql = QueryDefinition::COLUMN_MAP[$order['field']] ?? null;
			if (null === $dql) {
				continue;
			}
			$qb->addOrderBy($dql, 'desc' === strtolower($order['dir']) ? \SortDirection::Descending : \SortDirection::Ascending);
		}

		$qb->setMaxResults($definition->getLimit());

		return array_values(array_filter(
			$qb->getQuery()->getResult(),
			/** @phpstan-ignore instanceof.alwaysFalse */
			static fn (DbObject $row): bool => !$row instanceof UnknownDbObject,
		));
	}

	private function aliasFor(string $field): string
	{
		return preg_replace('/[^a-z0-9]/', '', $field).'Prop';
	}

	private function applyOperator(string $dql, string $op, string $placeholder): string
	{
		return match ($op) {
			'eq' => $dql.' = :'.$placeholder,
			'ne' => $dql.' != :'.$placeholder,
			'gt' => $dql.' > :'.$placeholder,
			'lt' => $dql.' < :'.$placeholder,
			'gte' => $dql.' >= :'.$placeholder,
			'lte' => $dql.' <= :'.$placeholder,
			'like' => $dql.' LIKE :'.$placeholder,
			default => $dql.' = :'.$placeholder,
		};
	}

	private function castValue(string $op, mixed $value): mixed
	{
		return match ($op) {
			'gt', 'lt', 'gte', 'lte' => is_numeric($value) ? (float) $value : $value,
			'like' => '%'.$this->escapeLike((string) $value).'%',
			default => $value,
		};
	}

	private function escapeLike(string $value): string
	{
		return addcslashes($value, '%\\_');
	}

	/**
	 * @param array{field:string, op:string, value:mixed} $filter
	 *
	 * @return list<int>
	 */
	private function resolveTaxonomyMatchingObjectIds(array $filter, ?int $siteId): array
	{
		if (null === $this->tableNames) {
			return [];
		}
		$taxonomySlug = substr($filter['field'], 9);
		$values = is_array($filter['value']) ? array_values($filter['value']) : [$filter['value']];
		$slugs = array_values(array_filter(array_map('strval', $values), static fn (string $s): bool => '' !== $s));
		if ('' === $taxonomySlug || [] === $slugs) {
			return [];
		}

		$conn = $this->em->getConnection();
		$objTable = $this->tableNames->resolve('object_lookup');
		$joinTable = $this->tableNames->resolve('object_taxonomy_terms');
		$effectiveSiteId = $siteId ?? 0;

		$winningTaxId = $conn->fetchOne(
			sprintf(
				'SELECT id FROM %s WHERE type = \'taxonomy\' AND taxonomy_slug = :taxSlug AND (site_id = :siteId OR site_id = 0) ORDER BY CASE WHEN site_id = :siteId THEN 0 ELSE 1 END LIMIT 1',
				$objTable,
			),
			['taxSlug' => $taxonomySlug, 'siteId' => $effectiveSiteId],
		);
		if (false === $winningTaxId) {
			return [];
		}
		$taxonomyId = (int) $winningTaxId;

		if ('descendants_of' === $filter['op']) {
			$termPaths = $conn->fetchFirstColumn(
				sprintf(
					'SELECT t.term_path FROM %s t WHERE t.term_taxonomy_id = :taxId AND t.term_slug IN (:slugs) AND (t.site_id = :siteId OR t.site_id = 0)',
					$objTable,
				),
				['taxId' => $taxonomyId, 'slugs' => $slugs, 'siteId' => $effectiveSiteId],
				['slugs' => ArrayParameterType::STRING],
			);
			if ([] === $termPaths) {
				return [];
			}
			$orClauses = [];
			$params = ['taxId' => $taxonomyId, 'siteId' => $effectiveSiteId];
			foreach ($termPaths as $idx => $path) {
				$p = (string) $path;
				$orClauses[] = sprintf('(t.term_path = :exact%d OR t.term_path LIKE :prefix%d)', $idx, $idx);
				$params['exact'.$idx] = $p;
				$params['prefix'.$idx] = $this->escapeLike($p).'/%';
			}
			$rows = $conn->fetchFirstColumn(
				sprintf(
					'SELECT DISTINCT ott.object_id FROM %s ott INNER JOIN %s t ON t.id = ott.term_id WHERE ott.taxonomy_id = :taxId AND (ott.site_id = :siteId OR ott.site_id = 0) AND (%s)',
					$joinTable,
					$objTable,
					implode(' OR ', $orClauses),
				),
				$params,
			);

			return array_map('intval', $rows);
		}

		$rows = $conn->fetchFirstColumn(
			sprintf(
				'SELECT DISTINCT ott.object_id FROM %s ott INNER JOIN %s t ON t.id = ott.term_id WHERE ott.taxonomy_id = :taxId AND t.term_slug IN (:slugs) AND (ott.site_id = :siteId OR ott.site_id = 0)',
				$joinTable,
				$objTable,
			),
			['taxId' => $taxonomyId, 'slugs' => $slugs, 'siteId' => $effectiveSiteId],
			['slugs' => ArrayParameterType::STRING],
		);

		return array_map('intval', $rows);
	}
}
