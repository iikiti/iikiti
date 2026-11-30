<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Cache;

use Doctrine\ORM\AbstractQuery;
use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Cache\Strategy\DoctrineResultCacheStrategy;
use iikiti\CMS\Cache\Strategy\NoCacheStrategy;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class DatabaseCacheManagerTest extends TestCase
{
	private const ENTITY = 'iikiti\CMS\Entity\Object\User';

	private ArrayAdapter $pool;

	protected function setUp(): void
	{
		$this->pool = new ArrayAdapter();
	}

	private function createManager(
		bool $cacheStateEnabled = true,
		?string $overrideStrategy = null,
		int $defaultTTL = 300,
	): DatabaseCacheManager {
		$cacheState = new CacheState($cacheStateEnabled);
		$cacheState->setOverrideStrategy($overrideStrategy);
		$registry = new CachingStrategyRegistry(
			[
				new DoctrineResultCacheStrategy($this->pool, $cacheState, $defaultTTL),
				new NoCacheStrategy(),
			]
		);

		return new DatabaseCacheManager($this->pool, $cacheState, $registry, $defaultTTL);
	}

	public function testGenerationStartsAtOne(): void
	{
		$manager = $this->createManager();
		self::assertSame(1, $manager->getGeneration(self::ENTITY));
	}

	public function testBumpGenerationIncrements(): void
	{
		$manager = $this->createManager();
		$manager->bumpGeneration(self::ENTITY);
		self::assertSame(2, $manager->getGeneration(self::ENTITY));

		$manager->bumpGeneration(self::ENTITY);
		self::assertSame(3, $manager->getGeneration(self::ENTITY));
	}

	public function testGenerateCacheKeyIncludesGenerationAndSite(): void
	{
		$manager = $this->createManager();

		$key = $manager->generateCacheKey(self::ENTITY, 'findByProperty', [
			'name' => 'username',
			'value' => 'jane',
		]);

		self::assertStringStartsWith('db_cache_v1_', $key);
		self::assertStringContainsString('User', $key);
		self::assertSame('_0', substr($key, (int) strrpos($key, '_')));
		self::assertDoesNotMatchRegularExpression('/[{}()\/\\@:]/', $key);
		$this->pool->getItem($key);
	}

	public function testGenerateCacheKeyChangesAfterInvalidate(): void
	{
		$manager = $this->createManager();
		$context = ['name' => 'username', 'value' => 'jane'];

		$before = $manager->generateCacheKey(self::ENTITY, 'findByProperty', $context);
		$manager->invalidate(self::ENTITY);
		$after = $manager->generateCacheKey(self::ENTITY, 'findByProperty', $context);

		self::assertNotSame($before, $after);
		self::assertStringStartsWith('db_cache_v2_', $after);
	}

	public function testGenerateCacheKeyTracksDependentClassesRegardlessOfOrder(): void
	{
		$manager = $this->createManager();
		$depA = 'iikiti\CMS\Entity\ObjectProperty';
		$depB = 'iikiti\CMS\Entity\Object\Site';

		$plain = $manager->generateCacheKey(self::ENTITY, 'findWithProperties', ['id' => 1]);
		$withDeps = $manager->generateCacheKey(self::ENTITY, 'findWithProperties', [
			'id' => 1,
			'dependentClasses' => [$depA, $depB],
		]);
		$reversedDeps = $manager->generateCacheKey(self::ENTITY, 'findWithProperties', [
			'id' => 1,
			'dependentClasses' => [$depB, $depA],
		]);

		self::assertNotSame($plain, $withDeps);
		self::assertSame($withDeps, $reversedDeps);

		$manager->invalidate($depA);
		$afterDepInvalidation = $manager->generateCacheKey(self::ENTITY, 'findWithProperties', [
			'id' => 1,
			'dependentClasses' => [$depA, $depB],
		]);

		self::assertNotSame($withDeps, $afterDepInvalidation);
	}

	public function testDecorateQueryAppliesCacheWhenEnabled(): void
	{
		$manager = $this->createManager();

		/** @var AbstractQuery<array-key,mixed>&\PHPUnit\Framework\MockObject\MockObject $query */
		$query = $this->createMock(AbstractQuery::class);
		$query->expects($this->once())->method('setResultCache');
		$query->expects($this->once())->
			method('enableResultCache')->
			with(300, self::stringStartsWith('db_cache_v1_'));

		$manager->decorateQuery($query, self::ENTITY, [
			'operation' => 'findOneBy',
			'options' => [],
			'criteria' => ['token' => 'abc'],
		]);
	}

	public function testDecorateQuerySkippedWhenDisabled(): void
	{
		$manager = $this->createManager(false);

		/** @var AbstractQuery<array-key,mixed>&\PHPUnit\Framework\MockObject\MockObject $query */
		$query = $this->createMock(AbstractQuery::class);
		$query->expects($this->never())->method('enableResultCache');

		$manager->decorateQuery($query, self::ENTITY, [
			'operation' => 'findOneBy',
			'options' => [],
		]);
	}

	public function testDecorateQuerySkippedWhenCacheOptionFalse(): void
	{
		$manager = $this->createManager();

		/** @var AbstractQuery<array-key,mixed>&\PHPUnit\Framework\MockObject\MockObject $query */
		$query = $this->createMock(AbstractQuery::class);
		$query->expects($this->never())->method('enableResultCache');

		$manager->decorateQuery($query, self::ENTITY, [
			'operation' => 'findOneBy',
			'options' => ['cache' => false],
		]);
	}

	public function testResolveTtlUsesOptionOrDefault(): void
	{
		$manager = $this->createManager(defaultTTL: 60);

		self::assertSame(60, $manager->resolveTtl([]));
		self::assertSame(120, $manager->resolveTtl(['cacheTTL' => 120]));
		self::assertSame(60, $manager->resolveTtl(['cacheTTL' => 'nope']));
	}

	public function testCacheResultWithMethodLevelStrategy(): void
	{
		$manager = $this->createManager(overrideStrategy: 'none');
		$invocations = 0;
		$result = $manager->cacheResult(
			self::ENTITY,
			'findBy',
			function () use (&$invocations) {
				++$invocations;

				return ['result'];
			},
			[]
		);

		self::assertSame(['result'], $result);
		self::assertSame(1, $invocations);
	}

	public function testGetAvailableStrategies(): void
	{
		$manager = $this->createManager();

		$available = $manager->getAvailableStrategies();
		$names = array_map(static fn ($metadata) => $metadata->name, $available);

		self::assertContains('doctrine_result_cache', $names);
		self::assertContains('none', $names);
	}
}
