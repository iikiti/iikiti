<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Command;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Service\DatabaseCacheManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BlueprintCommandsTest extends KernelTestCase
{
	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tableNames;
	private DatabaseCacheManager $cacheManager;
	private ?int $actorId = null;
	private string $actorUsername = '';
	/** @var list<int> */
	private array $createdSiteIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$this->entityManager = $container->get(EntityManagerInterface::class);
		$this->connection = $container->get(Connection::class);
		$this->tableNames = $container->get(DatabaseTableNameResolver::class);
		$this->cacheManager = $container->get(DatabaseCacheManager::class);

		$this->actorUsername = 'bp_cmd_'.bin2hex(random_bytes(4));
		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperty('username', $this->actorUsername);
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->actorId = (int) $user->getId();
	}

	protected function tearDown(): void
	{
		foreach ($this->createdSiteIds as $siteId) {
			$this->cleanupSite($siteId);
		}
		if (null !== $this->actorId) {
			$this->connection->executeStatement(
				$this->sql('DELETE FROM audit_log_entries WHERE site_id IN (:siteIds) OR object_id = :actorId'),
				['siteIds' => $this->createdSiteIds ?: [-1], 'actorId' => $this->actorId],
				['siteIds' => ArrayParameterType::INTEGER, 'actorId' => ParameterType::INTEGER],
			);
			$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id = :id'), ['id' => $this->actorId]);
			$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE id = :id'), ['id' => $this->actorId]);
		}
		if ([] !== $this->createdSiteIds) {
			$this->cacheManager->bumpGeneration(Site::class);
		}
		parent::tearDown();
	}

	public function testBlueprintListCommandOutputsAllFiveBlueprints(): void
	{
		$application = new Application(self::$kernel ?? throw new \LogicException('Kernel not booted.'));
		$tester = new CommandTester($application->find('iikiti:blueprint:list'));
		$exitCode = $tester->execute(['--json' => true]);

		self::assertSame(Command::SUCCESS, $exitCode);
		$decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		$slugs = array_column($decoded, 'slug');
		self::assertSame(['blog', 'corporate', 'docs-portal', 'intranet', 'storefront'], $slugs);
	}

	public function testBlueprintListCommandTableOutput(): void
	{
		$application = new Application(self::$kernel ?? throw new \LogicException('Kernel not booted.'));
		$tester = new CommandTester($application->find('iikiti:blueprint:list'));
		$exitCode = $tester->execute([]);

		self::assertSame(Command::SUCCESS, $exitCode);
		self::assertStringContainsString('Publication & Blog', $tester->getDisplay());
		self::assertStringContainsString('docs-portal', $tester->getDisplay());
	}

	public function testCreateSiteFromBlueprintCommand(): void
	{
		$application = new Application(self::$kernel ?? throw new \LogicException('Kernel not booted.'));
		$tester = new CommandTester($application->find('iikiti:site:create-from-blueprint'));
		$domain = 'bp-cmd-'.bin2hex(random_bytes(3)).'.example.test';

		$exitCode = $tester->execute([
			'blueprint' => 'docs-portal',
			'name' => 'CLI Docs',
			'domain' => $domain,
			'--creator' => $this->actorUsername,
			'--no-plugins' => true,
		]);

		self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		self::assertStringContainsString('?tour=blueprint:docs-portal', $tester->getDisplay());

		$siteId = $this->connection->fetchOne(
			$this->sql(
				'SELECT o.id FROM objects o '.
				'INNER JOIN object_properties p ON p.object_id = o.id '.
				"WHERE o.type = :siteType AND o.site_id = 0 AND p.name = :propName AND LOWER(p.value #>> '{}') = :domain LIMIT 1",
			),
			['siteType' => 'site', 'propName' => 'domain', 'domain' => strtolower($domain)],
		);
		self::assertNotFalse($siteId);
		$this->createdSiteIds[] = (int) $siteId;
	}

	public function testRejectsCombiningNoPluginsAndPluginFlag(): void
	{
		$application = new Application(self::$kernel ?? throw new \LogicException('Kernel not booted.'));
		$tester = new CommandTester($application->find('iikiti:site:create-from-blueprint'));
		$exitCode = $tester->execute([
			'blueprint' => 'blog',
			'name' => 'Conflict',
			'domain' => 'bp-conflict.example.test',
			'--creator' => $this->actorUsername,
			'--no-plugins' => true,
			'--plugin' => ['iikiti-feeds'],
		]);

		self::assertSame(Command::FAILURE, $exitCode);
		self::assertStringContainsString('Cannot combine --no-plugins with --plugin', $tester->getDisplay());
	}

	private function cleanupSite(int $siteId): void
	{
		$objectIds = array_map('intval', $this->connection->fetchFirstColumn(
			$this->sql('SELECT id FROM objects WHERE site_id = :siteId'),
			['siteId' => $siteId],
		));
		foreach (['page_route_paths', 'custom_content_route_paths', 'taxonomy_slug_registry', 'taxonomy_term_slug_registry', 'content_type_slug_registry', 'navigation_menu_slug_registry', 'navigation_menu_location_registry'] as $table) {
			$this->connection->executeStatement($this->sql(sprintf('DELETE FROM %s WHERE site_id = :siteId', $table)), ['siteId' => $siteId]);
		}
		if ([] !== $objectIds) {
			$this->connection->executeStatement($this->sql('DELETE FROM object_taxonomy_terms WHERE object_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
			$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
			$this->connection->executeStatement($this->sql('DELETE FROM content_revision_heads WHERE target_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
		}
		$this->connection->executeStatement($this->sql('DELETE FROM content_revision_heads WHERE target_type = :siteHome AND target_id = :targetId'), ['siteHome' => 'site_home', 'targetId' => $siteId]);
		$this->connection->executeStatement($this->sql("DELETE FROM content_revisions WHERE kind = 'autosave' AND (site_id = :siteId OR (site_id = 0 AND target_type = :siteHome AND target_id = :targetId))"), ['siteId' => $siteId, 'siteHome' => 'site_home', 'targetId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM site_transfer_table_row_map WHERE destination_site_id = :siteId'), ['siteId' => (string) $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM site_transfer_object_map WHERE destination_site_id = :siteId'), ['siteId' => (string) $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE site_id = :siteId'), ['siteId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id = :siteId'), ['siteId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE id = :siteId AND type = :siteType'), ['siteId' => $siteId, 'siteType' => 'site']);
	}

	private function sql(string $sql): string
	{
		return $this->tableNames->qualifySql($sql);
	}
}
