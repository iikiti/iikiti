<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Listener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\UnknownDbObjectClassGenerator;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\UnknownDbObject;
use iikiti\CMS\Plugin\DbObjectSubtypeProviderInterface;
use iikiti\CMS\Profiler\ProfilerTimer;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::loadClassMetadata)]
class DynamicDiscriminatorMapListener implements ResetInterface
{
	private const string CACHE_KEY_PREFIX = 'iikiti_retained_discriminators_v1_';
	private const string CACHE_GEN_KEY = 'iikiti_retained_discriminators_gen_v1';

	/** @var array<string,list<string>> */
	private array $inProcessRetained = [];

	/**
	 * @param iterable<DbObjectSubtypeProviderInterface> $subtypeProviders
	 */
	public function __construct(
		private readonly ManagerRegistry $registry,
		#[AutowireIterator('iikiti.cms.db_object_subtype')]
		private readonly iterable $subtypeProviders = [],
		private readonly ?UnknownDbObjectClassGenerator $unknownClassGenerator = null,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
		private readonly ?DatabaseTableNameResolver $tableNames = null,
		private readonly ?ProfilerTimer $timer = null,
		#[Autowire(service: 'cache.app')]
		private readonly ?CacheItemPoolInterface $cache = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
	}

	public function reset(): void
	{
		$this->inProcessRetained = [];
	}

	public function invalidateRetainedDiscriminatorCache(): void
	{
		$this->inProcessRetained = [];
		if (null === $this->cache || 'test' === $this->environment) {
			return;
		}
		try {
			$item = $this->cache->getItem(self::CACHE_GEN_KEY);
			$next = ($item->isHit() ? max(1, (int) $item->get()) : 1) + 1;
			$item->set($next);
			$this->cache->save($item);
		} catch (\Throwable) {
			// Best-effort invalidation.
		}
	}

	public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
	{
		$metadata = $args->getClassMetadata();

		if (DbObject::class !== $metadata->getName()) {
			return;
		}

		if (!$metadata->isRootEntity()) {
			return;
		}

		if (null !== $this->timer) {
			$this->timer->measure('iikiti.doctrine.discriminator_map', fn () => $this->buildDiscriminatorMap($metadata), 'doctrine');

			return;
		}

		$this->buildDiscriminatorMap($metadata);
	}

	/**
	 * @param ClassMetadata<object> $metadata
	 */
	private function buildDiscriminatorMap(ClassMetadata $metadata): void
	{
		$em = $this->registry->getManager();
		if (!$em instanceof EntityManager) {
			return;
		}

		$driver = $em->getConfiguration()->getMetadataDriverImpl();

		if (null === $driver) {
			return;
		}

		$baseFqcn = $metadata->getName();
		$map = [\strtolower($metadata->getReflectionClass()->getShortName()) => $baseFqcn];

		foreach ($driver->getAllClassNames() as $candidate) {
			if (!\is_subclass_of($candidate, $baseFqcn) || \is_subclass_of($candidate, UnknownDbObject::class)) {
				continue;
			}

			$reflection = new \ReflectionClass($candidate);
			if ($reflection->isAbstract()) {
				continue;
			}

			$discriminator = $this->resolveDiscriminatorKey($reflection);
			$this->registerMappingEntry($map, $discriminator, $candidate);
		}

		foreach ($this->subtypeProviders as $provider) {
			foreach ($provider->getDbObjectSubtypes() as $discriminator => $candidate) {
				if (!\class_exists($candidate) || !\is_subclass_of($candidate, $baseFqcn) || \is_subclass_of($candidate, UnknownDbObject::class)) {
					throw new \LogicException(sprintf('DbObject subtype "%s" for discriminator "%s" must be a concrete subclass of DbObject.', $candidate, $discriminator));
				}

				$reflection = new \ReflectionClass($candidate);
				if ($reflection->isAbstract()) {
					throw new \LogicException(sprintf('DbObject subtype "%s" for discriminator "%s" cannot be abstract.', $candidate, $discriminator));
				}

				$key = strtolower(trim($discriminator));
				if ('' === $key) {
					throw new \LogicException(sprintf('DbObject discriminator for "%s" cannot be empty.', $candidate));
				}

				$this->registerMappingEntry($map, $key, $candidate);
			}
		}

		$unknownTypes = null !== $this->timer ?
			$this->timer->measure('iikiti.doctrine.discriminator_retained', fn (): array => $this->discoverRetainedUnknownDiscriminators($em, $map), 'doctrine') :
			$this->discoverRetainedUnknownDiscriminators($em, $map);
		foreach ($unknownTypes as $unknownType) {
			if (null === $this->unknownClassGenerator) {
				break;
			}

			$proxyClass = $this->unknownClassGenerator->ensureClassForDiscriminator($unknownType);
			$this->registerMappingEntry($map, $unknownType, $proxyClass);
		}

		$metadata->discriminatorMap = [];
		$metadata->subClasses = [];
		$metadata->setDiscriminatorMap($map);
	}

	/**
	 * @param \ReflectionClass<object> $reflection
	 */
	private function resolveDiscriminatorKey(\ReflectionClass $reflection): string
	{
		$attributes = $reflection->getAttributes(DbObjectDiscriminator::class);
		if ([] !== $attributes) {
			/** @var DbObjectDiscriminator $attr */
			$attr = $attributes[0]->newInstance();
			$key = strtolower(trim($attr->value));
			if ('' === $key) {
				throw new \LogicException(sprintf('DbObjectDiscriminator on "%s" cannot be empty.', $reflection->getName()));
			}

			return $key;
		}

		return \strtolower($reflection->getShortName());
	}

	/**
	 * @param array<string, string> $map
	 */
	private function registerMappingEntry(array &$map, string $discriminator, string $class): void
	{
		if (isset($map[$discriminator]) && $map[$discriminator] !== $class) {
			throw new \LogicException(sprintf('Duplicate DbObject discriminator "%s": claimed by both "%s" and "%s".', $discriminator, $map[$discriminator], $class));
		}

		$map[$discriminator] = $class;
	}

	/**
	 * Discover persisted or plugin-recorded discriminator values that are no
	 * longer backed by a loaded entity class. Strictly skipped in database-free
	 * Consumer mode and resilient to offline/pre-migration databases.
	 *
	 * @param array<string, string> $knownMap
	 *
	 * @return list<string>
	 */
	private function discoverRetainedUnknownDiscriminators(EntityManager $em, array $knownMap): array
	{
		if ('consumer' === $this->applicationRole || null === $this->unknownClassGenerator) {
			return [];
		}

		$connection = $em->getConnection();
		$cacheKey = $this->buildRetainedCacheKey($em, $connection, $knownMap);
		if (isset($this->inProcessRetained[$cacheKey])) {
			return $this->inProcessRetained[$cacheKey];
		}

		$usePersistentCache = null !== $this->cache && 'test' !== $this->environment;
		if ($usePersistentCache) {
			try {
				$item = $this->cache->getItem($cacheKey);
				if ($item->isHit()) {
					$cached = $item->get();
					if (is_array($cached)) {
						/** @var list<string> $valid */
						$valid = array_values(array_filter($cached, fn (mixed $v): bool => $this->isValidRetainedDiscriminator($v)));
						$this->inProcessRetained[$cacheKey] = $valid;

						return $valid;
					}
				}
			} catch (\Throwable) {
				// Fall through to live discovery.
			}
		}

		$discovered = [];
		$allQueriesSucceeded = true;

		$registryTable = $this->resolveTableName($em, 'plugin_registry');
		$registryResult = $this->fetchFirstColumnSafely(
			$connection,
			sprintf('SELECT discriminators FROM %s WHERE discriminators IS NOT NULL', $registryTable),
		);
		if (!$registryResult['ok']) {
			$allQueriesSucceeded = false;
		}
		foreach ($registryResult['rows'] as $raw) {
			if (!is_string($raw) || '' === $raw) {
				continue;
			}
			$decoded = json_decode($raw, true);
			if (!is_array($decoded)) {
				continue;
			}
			foreach ($decoded as $type) {
				if ($this->isValidRetainedDiscriminator($type) && !isset($knownMap[$type])) {
					$discovered[$type] = true;
				}
			}
		}

		// On PostgreSQL, query `objects` directly to avoid the `object_lookup` view join
		// across object_identity and all partitions; fall back to `object_lookup` for
		// SchemaTool test databases that only materialize the mapped view/table name.
		$typesResult = ['ok' => false, 'rows' => []];
		if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			$objectsTable = $this->resolveTableName($em, 'objects');
			$typesResult = $this->fetchFirstColumnSafely(
				$connection,
				sprintf('SELECT DISTINCT type FROM %s WHERE type IS NOT NULL', $objectsTable),
			);
		}
		if (!$typesResult['ok']) {
			$lookupTable = $this->resolveTableName($em, 'object_lookup');
			$typesResult = $this->fetchFirstColumnSafely(
				$connection,
				sprintf('SELECT DISTINCT type FROM %s WHERE type IS NOT NULL', $lookupTable),
			);
		}
		if (!$typesResult['ok']) {
			$allQueriesSucceeded = false;
		}
		foreach ($typesResult['rows'] as $type) {
			if ($this->isValidRetainedDiscriminator($type) && !isset($knownMap[$type])) {
				$discovered[$type] = true;
			}
		}

		$result = array_slice(array_keys($discovered), 0, 256);
		if ($allQueriesSucceeded) {
			$this->inProcessRetained[$cacheKey] = $result;
			if ($usePersistentCache) {
				try {
					$item = $this->cache->getItem($cacheKey);
					$item->set($result);
					$item->expiresAfter('dev' === $this->environment ? 300 : 3600);
					$this->cache->save($item);
				} catch (\Throwable) {
					// Best-effort cache write.
				}
			}
		}

		return $result;
	}

	/**
	 * @param array<string, string> $knownMap
	 */
	private function buildRetainedCacheKey(EntityManager $em, Connection $connection, array $knownMap): string
	{
		$gen = 1;
		if (null !== $this->cache && 'test' !== $this->environment) {
			try {
				$item = $this->cache->getItem(self::CACHE_GEN_KEY);
				if ($item->isHit()) {
					$gen = max(1, (int) $item->get());
				} else {
					$item->set(1);
					$this->cache->save($item);
				}
			} catch (\Throwable) {
				$gen = 1;
			}
		}

		$params = $connection->getParams();
		$dbName = is_string($params['dbname'] ?? null) ? $params['dbname'] : '';
		$schema = $this->resolveTableName($em, 'objects');
		$knownKeys = array_keys($knownMap);
		sort($knownKeys);

		return self::CACHE_KEY_PREFIX.$gen.'_'.hash('sha256', implode('|', [
			$this->environment,
			$dbName,
			$schema,
			implode(',', $knownKeys),
		]));
	}

	/**
	 * Executes a speculative metadata discovery query without aborting an active
	 * SQL transaction on PostgreSQL when the schema has not yet migrated.
	 *
	 * @return array{ok:bool,rows:list<mixed>}
	 */
	private function fetchFirstColumnSafely(Connection $connection, string $sql): array
	{
		$useSavepoint = false;
		$savepoint = '';

		try {
			$useSavepoint = $connection->isTransactionActive() && $connection->getDatabasePlatform()->supportsSavepoints();
			if ($useSavepoint) {
				$savepoint = 'iikiti_disc_'.bin2hex(random_bytes(4));
				$connection->createSavepoint($savepoint);
			}

			$rows = $connection->fetchFirstColumn($sql);
			if ($useSavepoint) {
				$connection->releaseSavepoint($savepoint);
			}

			return ['ok' => true, 'rows' => $rows];
		} catch (\Throwable) {
			if ($useSavepoint && '' !== $savepoint) {
				try {
					$connection->rollbackSavepoint($savepoint);
				} catch (\Throwable) {
					// Best-effort cleanup; ignore savepoint teardown failures.
				}
			}

			return ['ok' => false, 'rows' => []];
		}
	}

	/**
	 * @phpstan-assert-if-true string $type
	 */
	private function isValidRetainedDiscriminator(mixed $type): bool
	{
		return is_string($type) && '' !== $type && strlen($type) <= 128 && 1 !== preg_match('/[\x00-\x1f\x7f]/', $type);
	}

	private function resolveTableName(EntityManager $em, string $table): string
	{
		if (null !== $this->tableNames) {
			return $this->tableNames->resolve($table);
		}

		if (!$em->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			return $table;
		}

		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (is_string($schema) && '' !== $schema && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
			return $schema.'.'.$table;
		}

		return $table;
	}
}
