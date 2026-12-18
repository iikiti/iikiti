<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Interfaces\SearchableRepositoryInterface;
use iikiti\CMS\ORM\QueryBuilder as OrmQueryBuilder;
use iikiti\CMS\Query\Identifier\Column;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Service\SearchResult;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Trait\RepositoryOptionCheckTrait;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Repository for database objects.
 * This is a high-level abstract class that individual object repositories
 * should extend. Provides convenience methods and query management.
 *
 * @template T of object
 *
 * @template-extends ServiceEntityRepository<T>
 */
abstract class ObjectRepository extends ServiceEntityRepository implements SearchableRepositoryInterface
{
	use RepositoryOptionCheckTrait;

	private ?PublishedContentContext $publishedContext = null;

	public function __construct(
		ManagerRegistry $registry,
		private SiteRegistry $siteRegistry,
		private DatabaseCacheManager $cacheManager,
		string $entityClass = DbObject::class,
	) {
		parent::__construct($registry, $entityClass);
	}

	#[Required]
	public function setPublishedContentContext(PublishedContentContext $publishedContext): void
	{
		$this->publishedContext = $publishedContext;
	}

	public function getCreator(DbObject $object): ?User
	{
		$creatorId = $object->getCreatorId();
		if (null === $creatorId) {
			return null;
		}

		return $this->getEntityManager()->getRepository(User::class)->find($creatorId);
	}

	/**
	 * @param array<string,mixed> $options
	 */
	public function createQueryBuilder($alias, $indexBy = null, array $options = []): QueryBuilder
	{
		$filterBySite = (bool) self::_checkOption(
			'filterBySite',
			$options,
			$this->_typeCheck_bool(...)
		);

		// Use the iikiti ORM query builder so criteria predicates inherit the
		// same inline-value safety contract as the DBAL query builder while
		// preserving Doctrine entity hydration and result caching. It is-a
		// Doctrine\ORM\QueryBuilder, so every ORM method and the cache
		// decorator keep working unchanged.
		$qb = new OrmQueryBuilder($this->getEntityManager());
		$qb->select($alias)->from($this->getEntityName(), $alias, $indexBy);

		if ($filterBySite) {
			$this->__filterBySite($qb);
		}
		$this->_applyPublishedQueryBuilderOptions($qb, $alias, $options);

		return $qb;
	}

	/**
	 * @param LockMode|int|null   $lockMode
	 * @param array<string,mixed> $options
	 *
	 * @return T|null
	 */
	public function find($id, $lockMode = null, $lockVersion = null, array $options = []): ?object
	{
		$identifier = $this->getClassMetadata()->getIdentifier()[0];
		if (is_array($id)) {
			if (!array_key_exists($identifier, $id)) {
				return null;
			}
			$id = $id[$identifier];
		}
		if (!is_int($id) && !is_string($id)) {
			return null;
		}
		$entity = $this->findOneBy(
			[$identifier => $id],
			null,
			$options
		);
		if (null !== $entity && null !== $lockMode) {
			if (LockMode::NONE !== $lockMode && 0 !== $lockMode) {
				$this->getEntityManager()->lock($entity, $lockMode, $lockVersion);
			}
		}

		return $entity;
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return list<T>
	 */
	public function findAll(array $options = []): array
	{
		return $this->findBy([], null, null, null, $options);
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return list<T>
	 */
	public function findBy(
		array $criteria,
		?array $orderBy = null,
		$limit = null,
		$offset = null,
		array $options = [],
	): array {
		$qb = $this->createQueryBuilder('o', null, $options);
		$this->_applyCriteriaToQueryBuilder($qb, $criteria);
		if (null !== $orderBy) {
			foreach ($orderBy as $field => $direction) {
				Column::assertValid($field);
				$qb->addOrderBy('o.'.$field, self::normalizeSortDirection($direction));
			}
		}
		if (null !== $limit) {
			$qb->setMaxResults($limit);
		}
		if (null !== $offset) {
			$qb->setFirstResult($offset);
		}

		$context = [
			'operation' => 'findBy',
			'options' => $options,
			'criteria' => $criteria,
			'orderBy' => $orderBy,
			'limit' => $limit,
			'offset' => $offset,
		];

		return array_values($this->_executeAndCache($qb, $context));
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return T|null
	 */
	public function findOneBy(
		array $criteria,
		?array $orderBy = null,
		array $options = [],
	): ?object {
		$qb = $this->createQueryBuilder('o', null, $options);
		$this->_applyCriteriaToQueryBuilder($qb, $criteria);
		if (null !== $orderBy) {
			foreach ($orderBy as $field => $direction) {
				Column::assertValid($field);
				$qb->addOrderBy('o.'.$field, self::normalizeSortDirection($direction));
			}
		}
		$qb->setMaxResults(1);

		$context = [
			'operation' => 'findOneBy',
			'options' => $options,
			'criteria' => $criteria,
			'orderBy' => $orderBy,
		];

		return $this->_executeAndCacheOne($qb, $context);
	}

	private static function normalizeSortDirection(string|\SortDirection $direction): \SortDirection
	{
		if ($direction instanceof \SortDirection) {
			return $direction;
		}

		return match (strtolower($direction)) {
			'asc' => \SortDirection::Ascending,
			'desc' => \SortDirection::Descending,
			default => throw new \InvalidArgumentException(sprintf('Invalid sort direction "%s".', $direction)),
		};
	}

	/**
	 * @param array<string,mixed>|QueryBuilder $criteriaOrBuilder
	 *
	 * @return array<string,int|string|null>|QueryBuilder
	 */
	protected function __filterBySite(
		array|QueryBuilder $criteriaOrBuilder = [],
	): array|QueryBuilder {
		$siteId = true === $this->getClassMetadata()->getReflectionClass()->getConstant('SITE_SPECIFIC') ?
			($this->siteRegistry::getCurrent()->getId()) :
			0;
		if ($criteriaOrBuilder instanceof QueryBuilder) {
			return $criteriaOrBuilder->setParameter('siteId', $siteId)->
				andWhere($criteriaOrBuilder->getAllAliases()[0].'.site = :siteId');
		}

		return array_merge(['site' => $siteId], $criteriaOrBuilder);
	}

	/**
	 * @param string|array<string>                    $name
	 * @param string|int|float|array<array-key,mixed> $value
	 * @param array<string,mixed>                     $options
	 *
	 * @return array<T>
	 */
	public function findByProperty(
		string|array $name,
		string|int|float|array $value,
		array $options = [],
	): array {
		$context = [
			'operation' => 'findByProperty',
			'options' => $options,
			'name' => $name,
			'value' => $value,
		];

		return $this->_executeAndCache($this->__findByProperty($name, $value, $options), $context);
	}

	/**
	 * @param string|array<string>                    $name
	 * @param string|int|float|array<array-key,mixed> $value
	 * @param array<string,mixed>                     $options
	 *
	 * @return T|null
	 */
	public function findOneByProperty(
		string|array $name,
		string|int|float|array $value,
		array $options = [],
	): ?object {
		$context = [
			'operation' => 'findOneByProperty',
			'options' => $options,
			'name' => $name,
			'value' => $value,
		];

		return $this->_executeAndCacheOne($this->__findByProperty($name, $value, $options), $context);
	}

	/**
	 * @param string|array<string>                    $name
	 * @param string|int|float|array<array-key,mixed> $value
	 * @param array<string,mixed>                     $options
	 */
	private function __findByProperty(
		string|array $name,
		string|int|float|array $value,
		array $options = [],
	): QueryBuilder {
		$indexBy = self::_checkOption(
			'indexBy',
			$options,
			$this->_typeCheck_stringOrArray(...)
		);
		$qb = $this->createQueryBuilder('o', $indexBy, $options);
		if (is_array($name)) {
			if (!is_array($value)) {
				throw new \InvalidArgumentException('$value is expected to be an array. '.get_debug_type($value).' provided.');
			}
			if (count($name) < 1) {
				throw new \InvalidArgumentException('Must be at least 1 criteria.');
			} elseif (count($name) !== count($value)) {
				throw new \InvalidArgumentException('Size of $name must match size of $comparison');
			}
			foreach ($name as $idx => $n) {
				$nextValue = $value[$idx];
				$qb->
					join(
						'o.properties',
						'p',
						Join::WITH,
						'p.name = :name AND '.
							'JSONB_CONTAINS(p.value, :value) = true'
					)->
					setParameter(':name', $n)->
					setParameter(':value', json_encode($nextValue));
			}
		} else {
			$qb->
				join(
					'o.properties',
					'p',
					Join::WITH,
					'p.name = :name AND '.
						'JSONB_CONTAINS(p.value, :value) = true'
				)->
				setParameter(':name', $name)->
				setParameter(':value', json_encode($value));
		}

		return $qb;
	}

	/**
	 * Whether caching should be applied for the given repository options.
	 *
	 * @param array<string,mixed> $options
	 */
	protected function _shouldCache(array $options): bool
	{
		return $this->cacheManager->isCachingEnabled($options);
	}

	protected function getBootstrapCacheTtl(): int
	{
		return $this->cacheManager->getBootstrapTtl();
	}

	/**
	 * Resolve the per-query cache TTL from options (null means default).
	 *
	 * @param array<string,mixed> $options
	 */
	protected function _cacheTTL(array $options): ?int
	{
		return self::_checkOption(
			'cacheTTL',
			$options,
			$this->_typeCheck_positiveInt(...)
		);
	}

	/**
	 * Apply the query cache (when enabled) and execute the query.
	 *
	 * @param array<string,mixed> $context
	 *
	 * @return array<T>
	 */
	protected function _executeAndCache(QueryBuilder $qb, array $context): array
	{
		$options = is_array($context['options'] ?? null) ? $context['options'] : [];
		$context['_published_override'] = $this->_publishedOverrideKey($options);

		return $this->_withPublishedScope($options, function () use ($qb, $context): array {
			$query = $qb->getQuery();
			$this->_applyCache($query, $context);

			return $query->getResult();
		});
	}

	/**
	 * Apply the query cache (when enabled) and execute the query.
	 *
	 * @param array<string,mixed> $context
	 *
	 * @return T|null
	 */
	protected function _executeAndCacheOne(QueryBuilder $qb, array $context): ?object
	{
		$options = is_array($context['options'] ?? null) ? $context['options'] : [];
		$context['_published_override'] = $this->_publishedOverrideKey($options);

		return $this->_withPublishedScope($options, function () use ($qb, $context): ?object {
			$query = $qb->getQuery();
			$this->_applyCache($query, $context);
			/** @var T|null $result */
			$result = $query->getOneOrNullResult();

			return $result;
		});
	}

	/**
	 * @param array<string,mixed> $options
	 */
	private function _applyPublishedQueryBuilderOptions(QueryBuilder $qb, string $alias, array $options): void
	{
		$filterByPublished = self::_checkOption('filterByPublished', $options, $this->_typeCheck_bool(...));
		$publishStates = self::_checkOption('publishStates', $options, $this->_typeCheck_stringList(...));
		$accessibleTo = self::_checkOption('accessibleTo', $options, $this->_typeCheck_user(...));
		$publishedAt = self::_checkOption('publishedAt', $options, $this->_typeCheck_nullableDateTime(...));

		if (is_array($publishStates) && [] !== $publishStates) {
			$qb->andWhere($alias.'.publishState IN (:_publishStates)')->
				setParameter('_publishStates', array_values($publishStates));
		}

		if ($accessibleTo instanceof User) {
			$creatorId = $accessibleTo->getId();
			if (null !== $creatorId) {
				$qb->andWhere(sprintf('(%1$s.isPublished IS NULL OR (%1$s.isPublished = :_accessPublished AND (%1$s.unpublishAt IS NULL OR %1$s.unpublishAt > :_accessNow)) OR %1$s.creator_id = :_accessCreatorId)', $alias))->
					setParameter('_accessPublished', true)->
					setParameter('_accessNow', new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->
					setParameter('_accessCreatorId', $creatorId);
			} else {
				$qb->andWhere(sprintf('(%1$s.isPublished IS NULL OR (%1$s.isPublished = :_accessPublished AND (%1$s.unpublishAt IS NULL OR %1$s.unpublishAt > :_accessNow)))', $alias))->
					setParameter('_accessPublished', true)->
					setParameter('_accessNow', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			}

			return;
		}

		if (true === $filterByPublished && null === $publishedAt && (null === $publishStates || [] === $publishStates)) {
			$qb->andWhere(sprintf('(%1$s.isPublished IS NULL OR (%1$s.isPublished = :_pubPublished AND (%1$s.unpublishAt IS NULL OR %1$s.unpublishAt > :_pubNow)))', $alias))->
				setParameter('_pubPublished', true)->
				setParameter('_pubNow', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		}
	}

	/**
	 * @template TResult
	 *
	 * @param array<string,mixed> $options
	 * @param callable(): TResult $callback
	 *
	 * @return TResult
	 */
	private function _withPublishedScope(array $options, callable $callback): mixed
	{
		if (null === $this->publishedContext) {
			return $callback();
		}

		$filterByPublished = $options['filterByPublished'] ?? null;
		$publishedAt = $options['publishedAt'] ?? null;
		$publishStates = $options['publishStates'] ?? null;
		$accessibleTo = $options['accessibleTo'] ?? null;

		if (is_array($publishStates) && [] !== $publishStates) {
			return $this->publishedContext->runUnfiltered($callback);
		}
		if ($accessibleTo instanceof User) {
			return $this->publishedContext->runUnfiltered($callback);
		}
		if ($publishedAt instanceof \DateTimeInterface) {
			return $this->publishedContext->runAsOf(\DateTimeImmutable::createFromInterface($publishedAt), $callback);
		}
		if (false === $filterByPublished) {
			return $this->publishedContext->runUnfiltered($callback);
		}
		if (true === $filterByPublished) {
			return $this->publishedContext->runLiveOnly($callback);
		}

		return $callback();
	}

	/** @param array<string,mixed> $options */
	private function _publishedOverrideKey(array $options): string
	{
		if (is_array($options['publishStates'] ?? null) && [] !== $options['publishStates']) {
			return 'states:'.implode(',', $options['publishStates']);
		}
		if (($options['accessibleTo'] ?? null) instanceof User) {
			return 'user:'.(string) ($options['accessibleTo']->getId() ?? 'anon');
		}
		if (($options['publishedAt'] ?? null) instanceof \DateTimeInterface) {
			return 'as_of:'.$options['publishedAt']->format(\DateTimeInterface::ATOM);
		}
		if (array_key_exists('filterByPublished', $options) && null !== $options['filterByPublished']) {
			return true === $options['filterByPublished'] ? 'live' : 'unfiltered';
		}

		return 'inherit';
	}

	/**
	 * @param AbstractQuery<mixed,mixed> $query
	 * @param array<string,mixed>        $context
	 */
	private function _applyCache(AbstractQuery $query, array $context): void
	{
		if ($this->_shouldCache($context['options'] ?? [])) {
			$this->cacheManager->decorateQuery($query, $this->getEntityName(), $context);
		}
	}

	/**
	 * Convert criteria into WHERE conditions on the query builder.
	 *
	 * @param array<string,mixed> $criteria
	 */
	private function _applyCriteriaToQueryBuilder(QueryBuilder $qb, array $criteria): void
	{
		$expr = $qb->expr();
		foreach ($criteria as $field => $value) {
			if ('' === $field) {
				continue;
			}

			Column::assertValid($field);
			$column = 'o.'.$field;
			$parameter = 'crit_'.preg_replace('/[^a-zA-Z0-9_]/', '_', $field);

			if (is_array($value)) {
				if ([] === $value) {
					$qb->andWhere($expr->andX(
						$expr->isNull($column),
						$expr->isNotNull($column)
					));
					continue;
				}
				$qb->andWhere($expr->in($column, ':'.$parameter));
				$qb->setParameter($parameter, $value);
			} elseif (null === $value) {
				$qb->andWhere($expr->isNull($column));
			} else {
				$qb->andWhere($expr->eq($column, ':'.$parameter));
				$qb->setParameter($parameter, $value);
			}
		}
	}

	public function search(string $query, array $options = []): SearchResult
	{
		return new SearchResult();
	}

	/**
	 * Determine the search index slug based on the object type and context.
	 */
	protected function determineSearchIndexSlug(): string
	{
		return 'frontend';
	}

	public function getDiscriminatorKey(?string $classname = null): ?string
	{
		if (null !== $classname) {
			/** @var class-string<object> $classname */
			$cmd = $this->getEntityManager()->getClassMetadata($classname);
		} else {
			$cmd = $this->getClassMetadata();
		}

		if (!$cmd->isRootEntity()) {
			/** @var class-string<object> $rootName */
			$rootName = $cmd->rootEntityName;
			$rcmd = $this->getEntityManager()->getClassMetadata($rootName);
		} else {
			$rcmd = $cmd;
		}

		$key = array_find_key($rcmd->discriminatorMap, fn ($name) => $name === $cmd->getName());

		return is_string($key) ? $key : null;
	}

	/**
	 * @param list<mixed> $arguments
	 *
	 * @return T|array<T>|null
	 */
	public function __call(string $name, array $arguments): mixed
	{
		// TODO: Add site filter
		return parent::__call($name, $arguments);
	}
}
