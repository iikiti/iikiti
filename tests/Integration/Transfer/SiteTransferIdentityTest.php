<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Transfer;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Transfer\Identity\EntityKeyResolver;
use iikiti\CMS\Transfer\Identity\IdentityMode;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use iikiti\CMS\Transfer\SiteTransferImporter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class SiteTransferIdentityTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private Connection $connection;
	private SiteTransferImporter $importer;
	private SiteTransferCatalog $catalog;
	private EntityKeyResolver $resolver;
	private string $schema;
	/** @var list<int> */
	private array $createdObjectIds = [];
	private int $adminId = 0;

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$this->em = $container->get(EntityManagerInterface::class);
		$this->connection = $container->get(Connection::class);
		$this->importer = $container->get(SiteTransferImporter::class);
		$this->catalog = $container->get(SiteTransferCatalog::class);
		$this->resolver = $container->get(EntityKeyResolver::class);
		$this->schema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$user = $this->em->getRepository(User::class)->findOneBy([]);
		if ($user instanceof User && null !== $user->getId()) {
			$this->adminId = (int) $user->getId();
		} else {
			self::markTestSkipped('No user row found in root_test.');
		}
	}

	protected function tearDown(): void
	{
		$this->em->clear();
		foreach (array_reverse($this->createdObjectIds) as $id) {
			$this->connection->executeStatement(sprintf('DELETE FROM %s.site_transfer_object_map WHERE destination_object_id = :id', $this->schema), ['id' => (string) $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s.object_lookup WHERE id = :id', $this->schema), ['id' => $id]);
		}
		parent::tearDown();
	}

	public function testPrePersistGeneratesUuidV7AndTriggerEnforcesImmutability(): void
	{
		$site = new Site();
		$site->setCreatorId($this->adminId);
		$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$site->setSiteId(0);
		$this->em->persist($site);
		$this->em->flush();

		$siteId = (int) $site->getId();
		$this->createdObjectIds[] = $siteId;
		$uuid = $site->getUuid();

		self::assertNotNull($uuid);
		self::assertTrue(Uuid::isValid($uuid));
		self::assertInstanceOf(UuidV7::class, Uuid::fromString($uuid));

		// Batch resolver finds it in one call.
		$resolved = $this->resolver->resolveObjectsByUuids([$uuid]);
		self::assertArrayHasKey($uuid, $resolved);
		self::assertSame($siteId, $resolved[$uuid]['id']);

		// SQL update trigger rejects changing uuid.
		$this->expectException(\Throwable::class);
		$this->expectExceptionMessage('object UUIDs are immutable');
		$this->connection->executeStatement(
			sprintf('UPDATE %s.object_lookup SET uuid = :newUuid WHERE id = :id', $this->schema),
			['newUuid' => Uuid::v7()->toRfc4122(), 'id' => $siteId],
		);
	}

	public function testPreserveModeKeepsUuidAndRejectsCrossSiteCollision(): void
	{
		$siteA = $this->createSite();
		$siteB = $this->createSite();

		$targetUuid = Uuid::v7()->toRfc4122();
		$payload = [
			'sourceInstanceId' => '01950000-0000-7000-8000-000000000101',
			'sourceSiteId' => '1',
			'destinationSiteId' => (string) $siteA->getId(),
			'record' => [
				'sourceId' => '900001',
				'type' => Template::class,
				'siteId' => '1',
				'uuid' => $targetUuid,
				'fields' => [],
				'properties' => ['name' => 'Preserved Template'],
			],
		];

		$this->importer->importRecordDirect($payload, $this->adminId, null, IdentityMode::PRESERVE);
		$found = $this->resolver->resolveObjectsByUuids([$targetUuid]);
		self::assertArrayHasKey($targetUuid, $found);
		$createdId = $found[$targetUuid]['id'];
		$this->createdObjectIds[] = $createdId;
		self::assertSame((int) $siteA->getId(), $found[$targetUuid]['siteId']);

		// Importing same UUID into site B in PRESERVE mode must fail closed.
		$payloadSiteB = $payload;
		$payloadSiteB['destinationSiteId'] = (string) $siteB->getId();
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('already exists in site');
		$this->importer->importRecordDirect($payloadSiteB, $this->adminId, null, IdentityMode::PRESERVE);
	}

	public function testPreserveModeRejectsCrossTypeCollision(): void
	{
		$site = $this->createSite();
		$targetUuid = Uuid::v7()->toRfc4122();

		$this->importer->importRecordDirect([
			'sourceInstanceId' => '01950000-0000-7000-8000-000000000102',
			'sourceSiteId' => '1',
			'destinationSiteId' => (string) $site->getId(),
			'record' => [
				'sourceId' => '900002',
				'type' => Template::class,
				'siteId' => '1',
				'uuid' => $targetUuid,
				'fields' => [],
				'properties' => ['name' => 'Original Template'],
			],
		], $this->adminId, null, IdentityMode::PRESERVE);

		$found = $this->resolver->resolveObjectsByUuids([$targetUuid]);
		self::assertArrayHasKey($targetUuid, $found);
		$this->createdObjectIds[] = $found[$targetUuid]['id'];

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('already exists with type');
		$this->importer->importRecordDirect([
			'sourceInstanceId' => '01950000-0000-7000-8000-000000000102',
			'sourceSiteId' => '1',
			'destinationSiteId' => (string) $site->getId(),
			'record' => [
				'sourceId' => '900003',
				'type' => ReusableBlock::class,
				'siteId' => '1',
				'uuid' => $targetUuid,
				'fields' => ['reusableSlug' => 'collision-block-'.bin2hex(random_bytes(3))],
				'properties' => [],
			],
		], $this->adminId, null, IdentityMode::PRESERVE);
	}

	public function testFreshModeMintsNewUuidWithoutCollision(): void
	{
		$site = $this->createSite();
		$sourceUuid = Uuid::v7()->toRfc4122();
		$instanceA = '01950000-0000-7000-8000-000000000103';
		$instanceB = '01950000-0000-7000-8000-000000000104';

		$this->importer->importRecordDirect([
			'sourceInstanceId' => $instanceA,
			'sourceSiteId' => '1',
			'destinationSiteId' => (string) $site->getId(),
			'record' => [
				'sourceId' => '900010',
				'type' => Template::class,
				'siteId' => '1',
				'uuid' => $sourceUuid,
				'fields' => [],
				'properties' => ['name' => 'Fresh Clone 1'],
			],
		], $this->adminId, null, IdentityMode::FRESH);

		$this->importer->importRecordDirect([
			'sourceInstanceId' => $instanceB,
			'sourceSiteId' => '1',
			'destinationSiteId' => (string) $site->getId(),
			'record' => [
				'sourceId' => '900010',
				'type' => Template::class,
				'siteId' => '1',
				'uuid' => $sourceUuid,
				'fields' => [],
				'properties' => ['name' => 'Fresh Clone 2'],
			],
		], $this->adminId, null, IdentityMode::FRESH);

		// Neither clone should carry the source UUID.
		self::assertSame([], $this->resolver->resolveObjectsByUuids([$sourceUuid]));

		$mappedIds = $this->connection->fetchFirstColumn(
			sprintf('SELECT destination_object_id FROM %s.site_transfer_object_map WHERE source_instance_id IN (?, ?)', $this->schema),
			[$instanceA, $instanceB],
		);
		self::assertCount(2, $mappedIds);
		foreach ($mappedIds as $id) {
			$this->createdObjectIds[] = (int) $id;
		}
		self::assertNotSame($mappedIds[0], $mappedIds[1]);
	}

	private function createSite(): Site
	{
		$site = new Site();
		$site->setCreatorId($this->adminId);
		$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$site->setSiteId(0);
		$this->em->persist($site);
		$this->em->flush();
		$this->createdObjectIds[] = (int) $site->getId();

		return $site;
	}
}
