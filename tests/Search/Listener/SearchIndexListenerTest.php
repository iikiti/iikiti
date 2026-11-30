<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Listener\SearchIndexListener;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Search\Strategy\SearchEngineInterface;
use iikiti\CMS\Search\Strategy\SearchEngineRegistry;
use PHPUnit\Framework\TestCase;

final class SearchIndexListenerTest extends TestCase
{
	public function testObjectPropertyChangesTriggerOwnerReindexWithoutReflectionType(): void
	{
		$page = new Page();
		$pageId = new \ReflectionProperty(DbObject::class, 'id');
		$pageId->setValue($page, 77);

		$publicProp = new ObjectProperty();
		$publicProp->setName('dynamic_blocks');
		$publicProp->setValue(['blocks' => []]);
		$publicProp->setObject($page);

		$secretPage = new Page();
		$pageId->setValue($secretPage, 88);

		$secretProp = new ObjectProperty();
		$secretProp->setName('api_key');
		$secretProp->writeEncryptedSecretPayload(['version' => 1, 'nonce' => 'n', 'ciphertext' => 'c']);
		$secretProp->setObject($secretPage);

		$index = new SearchIndex('frontend', 'Frontend');
		$indexRepo = self::createStub(SearchIndexRepository::class);
		$indexRepo->method('findBy')->willReturn([$index]);

		$engine = $this->createMock(SearchEngineInterface::class);
		$engine->method('getName')->willReturn('postgresql');
		$engine->expects(self::once())->method('reindexObject')->with($index, $page);

		$registry = new SearchEngineRegistry([$engine], 'postgresql');
		$indexManager = new IndexManager($registry, $indexRepo, true);

		$metadata = self::createStub(ClassMetadata::class);
		$metadata->discriminatorValue = 'page';

		$uow = self::createStub(UnitOfWork::class);
		$uow->method('getScheduledEntityDeletions')->willReturn([]);
		$uow->method('getScheduledEntityInsertions')->willReturn([$publicProp]);
		$uow->method('getScheduledEntityUpdates')->willReturn([$publicProp, $secretProp]);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getUnitOfWork')->willReturn($uow);
		$em->method('getClassMetadata')->willReturn($metadata);

		$listener = new SearchIndexListener($indexManager);
		$listener->onFlush(new OnFlushEventArgs($em));
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	public function testDeletionsSnapshotIdAndRemoveFromSystemLockedIndexesBeforeDoctrineClearsId(): void
	{
		$deletedPage = new Page();
		$pageId = new \ReflectionProperty(DbObject::class, 'id');
		$pageId->setValue($deletedPage, 99);

		$frontendIndex = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$adminIndex = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);
		$adminIndex->setSystemLocked(true);

		$indexRepo = self::createStub(SearchIndexRepository::class);
		$indexRepo->method('findBy')->willReturn([$frontendIndex, $adminIndex]);

		/** @var \ArrayObject<int,array{slug:string,type:string,id:int|string}> $removed */
		$removed = new \ArrayObject();
		$engine = new class($removed) implements SearchEngineInterface {
			/** @param \ArrayObject<int,array{slug:string,type:string,id:int|string}> $removed */
			public function __construct(private readonly \ArrayObject $removed)
			{
			}

			public function getName(): string
			{
				return 'postgresql';
			}

			public function getLabel(): string
			{
				return 'PG';
			}

			public function supportsPlatform(\Doctrine\DBAL\Platforms\AbstractPlatform $platform): bool
			{
				return true;
			}

			public function getDefaultLanguage(): string
			{
				return 'english';
			}

			public function getIndexTableName(SearchIndex $config): string
			{
				return 'search_'.$config->getSlug();
			}

			public function createIndex(SearchIndex $config): void
			{
			}

			public function dropIndex(SearchIndex $config): void
			{
			}

			public function rebuildIndex(SearchIndex $config): void
			{
			}

			public function reindexObject(SearchIndex $config, DbObject $object): void
			{
			}

			public function removeFromIndex(SearchIndex $config, DbObject $object): void
			{
			}

			public function removeFromIndexByIdentity(SearchIndex $config, string $objectType, int|string $objectId): void
			{
				$this->removed->append(['slug' => $config->getSlug(), 'type' => $objectType, 'id' => $objectId]);
			}

			public function search(SearchIndex $config, \iikiti\CMS\Search\Service\SearchParams $params, string $query): \iikiti\CMS\Search\Service\SearchResult
			{
				return new \iikiti\CMS\Search\Service\SearchResult([], 0, 10, 0, [], 0.0);
			}

			public function autocomplete(SearchIndex $config, string $query, int $limit): array
			{
				return [];
			}

			public function buildIndexColumns(SearchIndex $config): array
			{
				return [];
			}

			public function buildReindexQuery(SearchIndex $config): \Doctrine\DBAL\Query\QueryBuilder
			{
				throw new \BadMethodCallException();
			}
		};

		$registry = new SearchEngineRegistry([$engine], 'postgresql');
		$indexManager = new IndexManager($registry, $indexRepo, true);

		$metadata = self::createStub(ClassMetadata::class);
		$metadata->discriminatorValue = 'Page';

		$uow = self::createStub(UnitOfWork::class);
		$uow->method('getScheduledEntityDeletions')->willReturn([$deletedPage]);
		$uow->method('getScheduledEntityInsertions')->willReturn([]);
		$uow->method('getScheduledEntityUpdates')->willReturn([]);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getUnitOfWork')->willReturn($uow);
		$em->method('getClassMetadata')->willReturn($metadata);

		$listener = new SearchIndexListener($indexManager);
		$listener->onFlush(new OnFlushEventArgs($em));

		// Simulate Doctrine UnitOfWork clearing the primary key before postFlush() executes.
		$pageId->setValue($deletedPage, null);

		$listener->postFlush(new PostFlushEventArgs($em));

		self::assertSame([
			['slug' => 'frontend', 'type' => 'page', 'id' => 99],
			['slug' => 'admin', 'type' => 'page', 'id' => 99],
		], $removed->getArrayCopy());

		// Verify onClear()/reset() clears buffered entries cleanly.
		$listener->onFlush(new OnFlushEventArgs($em));
		$listener->onClear();
		$removed->exchangeArray([]);
		$listener->postFlush(new PostFlushEventArgs($em));
		self::assertSame([], $removed->getArrayCopy());
	}
}
