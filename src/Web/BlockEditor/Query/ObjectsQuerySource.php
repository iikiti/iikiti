<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Query;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Entity\UnknownDbObject;
use Psr\Cache\CacheItemPoolInterface;
use iikiti\CMS\Service\DatabaseCacheManager;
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
	) {
	}

	public function getName(): string
	{
		return 'objects';
	}

	#[\Override]
	public function execute(QueryDefinition $definition, ?int $siteId): array
	{
		if (null !== $this->publishedContext && ($this->publishedContext->isAsOf() || $this->publishedContext->isUserScoped())) {
			return $this->runQuery($definition, $siteId);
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

		$results = $this->runQuery($definition, $siteId);
		$item->set($results);
		$item->expiresAfter(300);
		$this->cache->save($item);

		return $results;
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

		$qb = $this->em->createQueryBuilder()->
			select('o')->
			from(DbObject::class, 'o');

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
		if ('' !== $definition->getObjectType()) {
			$qb->andWhere('o INSTANCE OF :objectType')->
				setParameter('objectType', $definition->getObjectType());
		}

		// Site scoping (always applied).
		if (null !== $siteId) {
			$qb->andWhere('o.site = :site')->
				setParameter('site', $siteId);
		}

		// Whitelisted column filters.
		$param = 0;
		foreach ($definition->getFilters() as $filter) {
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
			$qb->addOrderBy($dql, $order['dir']);
		}

		$qb->setMaxResults($definition->getLimit());

		return array_values(array_filter(
			$qb->getQuery()->getResult(),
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
}
