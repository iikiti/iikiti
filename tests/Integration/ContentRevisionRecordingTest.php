<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;
use iikiti\CMS\Web\BlockEditor\Workflow\RecordingSaveWorkflow;
use iikiti\CMS\Web\BlockEditor\Workflow\SaveWorkflowRegistry;
use iikiti\Extension\ContentOptimization\Web\ContentOptimizationEditorSettingsHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;

/**
 * End-to-end recording through the real save workflow registry, settings
 * manager, Doctrine listeners and PostgreSQL. Runs in autocommit (two
 * connections are needed for the lock tests) and cleans up what it creates.
 */
final class ContentRevisionRecordingTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private const SCHEMA = 'iikiti_iikiti';
	private const SITE_A = 1;
	private const SITE_B = 9;

	private EntityManagerInterface $entityManager;
	private Connection $connection;
	/** @var list<int> */
	private array $createdIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, true);
		$site = new Site();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($site, self::SITE_A);
		SiteRegistry::pushSite($site);
	}

	protected function tearDown(): void
	{
		$connection = $this->connection;
		if ($connection->isTransactionActive()) {
			$connection->rollBack();
		}
		foreach (array_reverse($this->createdIds) as $id) {
			$connection->executeStatement(sprintf('DELETE FROM %s.object_properties WHERE object_id = :id', self::SCHEMA), ['id' => $id]);
			$connection->executeStatement(sprintf('DELETE FROM %s.object_lookup WHERE id = :id', self::SCHEMA), ['id' => $id]);
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testContainerResolvesAllRevisionServicesWithoutCircularDependency(): void
	{
		$container = self::getContainer();
		self::assertInstanceOf(SaveWorkflowRegistry::class, $container->get(SaveWorkflowRegistry::class));
		self::assertInstanceOf(EditorSettingsManager::class, $container->get(EditorSettingsManager::class));
		$registry = $container->get(RevisionTargetRegistry::class);
		self::assertInstanceOf(RevisionTargetRegistry::class, $registry);
		self::assertInstanceOf(ContentTargetLock::class, $container->get(ContentTargetLock::class));
		self::assertInstanceOf(ContentOptimizationEditorSettingsHandler::class, $container->get(ContentOptimizationEditorSettingsHandler::class));

		self::assertContains('template', $registry->types());
		self::assertContains('object', $registry->types());
		self::assertContains('site_home', $registry->knownTypes());
	}

	public function testSavesPublishAndCoalescingProduceTheExpectedHistory(): void
	{
		$authorA = $this->createUser('A');
		$authorB = $this->createUser('B');
		$template = $this->createTemplate();
		$id = (int) $template->getId();

		$workflow = self::getService(SaveWorkflowRegistry::class)->default();
		self::assertInstanceOf(RecordingSaveWorkflow::class, $workflow);

		$treeOne = $this->tree('one');
		$treeTwo = $this->tree('two');
		self::assertTrue($workflow->save('template', $id, $treeOne, null, $authorA)['ok']);
		// Same author inside the autosave window: nothing is captured on this save.
		self::assertTrue($workflow->save('template', $id, $this->tree('one-b'), null, $authorA)['ok']);
		// A different author: the pre-save draft is captured immediately, credited to the previous author.
		self::assertTrue($workflow->save('template', $id, $treeTwo, null, $authorB)['ok']);
		self::assertTrue($workflow->publish('template', $id, $authorB)['ok']);

		$rows = $this->revisionRows($id);
		self::assertSame(
			[['autosave', 'draft', 1, (string) $authorA->getId()], ['autosave', 'draft', 2, (string) $authorB->getId()], ['publish', 'published', 3, (string) $authorB->getId()]],
			array_map(static fn (array $r): array => [$r['kind'], $r['state'], (int) $r['revision_number'], null === $r['author_id'] ? null : (string) $r['author_id']], $rows),
		);
		self::assertSame($treeTwo, json_decode($rows[2]['blocks'], true));
		self::assertSame(self::SITE_A, (int) $rows[2]['site_id']);
		self::assertStringStartsWith('revision-a-', (string) $rows[0]['author_label']);
	}

	public function testSettingsSaveAndPublishAreRecorded(): void
	{
		$author = $this->createUser('S');
		$template = $this->createTemplate();
		$id = (int) $template->getId();
		$manager = self::getService(EditorSettingsManager::class);

		self::assertTrue($manager->save($template, ['seo' => ['title' => 'Hello']], null, $author)['ok']);
		$fresh = $this->entityManager->find(Template::class, $id);
		self::assertInstanceOf(Template::class, $fresh);
		self::assertTrue($manager->publish($fresh, null, $author)['ok']);

		$kinds = array_column($this->revisionRows($id), 'kind');
		self::assertContains('settings_publish', $kinds);
		$published = array_values(array_filter($this->revisionRows($id), static fn (array $r): bool => 'settings_publish' === $r['kind']))[0];
		self::assertSame(['seo' => ['title' => 'Hello']], json_decode($published['settings'], true));
		self::assertSame('published', $published['state']);
	}

	public function testRevisionsFollowTheTargetWhenItsSiteChangesThroughTheOrm(): void
	{
		$author = $this->createUser('M');
		$template = $this->createTemplate();
		$id = (int) $template->getId();
		$workflow = self::getService(SaveWorkflowRegistry::class)->default();
		$workflow->save('template', $id, $this->tree('moving'), null, $author);
		$workflow->publish('template', $id, $author);
		self::assertCount(2, $this->revisionRows($id));

		$managed = $this->entityManager->find(Template::class, $id);
		self::assertInstanceOf(Template::class, $managed);
		$managed->setSiteId(self::SITE_B);
		$this->entityManager->flush();

		$sites = array_unique(array_map(static fn (array $r): int => (int) $r['site_id'], $this->revisionRows($id)));
		self::assertSame([self::SITE_B], array_values($sites));
	}

	public function testSavingUsesOrmWritesSoExistingFlushListenersObserveThem(): void
	{
		$author = $this->createUser('L');
		$template = $this->createTemplate($this->tree('initial'));
		$seen = new class {
			/** @var list<string> */
			public array $insertedClasses = [];

			public function onFlush(OnFlushEventArgs $args): void
			{
				foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
					$this->insertedClasses[] = $entity::class;
				}
			}
		};
		$this->entityManager->getEventManager()->addEventListener(Events::onFlush, $seen);

		self::getService(SaveWorkflowRegistry::class)->default()->save('template', (int) $template->getId(), $this->tree('observed'), null, $author);

		self::assertContains(ContentRevision::class, $seen->insertedClasses);
		self::assertContains(ObjectProperty::class, $seen->insertedClasses);
	}

	public function testLockedTargetIsReloadedFreshAfterTheLockWasAcquired(): void
	{
		$template = $this->createTemplate(['main' => [['id' => 'v1']]]);
		$id = (int) $template->getId();
		$stale = $this->entityManager->find(Template::class, $id);
		self::assertInstanceOf(Template::class, $stale);
		$draftProp = $stale->getProperties()->get('blocks_draft');
		self::assertNotNull($draftProp);
		self::assertSame(['main' => [['id' => 'v1']]], $draftProp->getValue());

		// Another transaction commits a newer draft behind this entity manager's back.
		$other = DriverManager::getConnection($this->connection->getParams());
		$other->executeStatement(
			sprintf("UPDATE %s.object_properties SET value = :value WHERE object_id = :id AND name = 'blocks_draft'", self::SCHEMA),
			['value' => json_encode(['main' => [['id' => 'v2']]], JSON_THROW_ON_ERROR), 'id' => $id],
		);
		$other->close();

		$blocks = self::getService(ContentTargetLock::class)->run(
			'template',
			$id,
			static fn (RevisionTargetProviderInterface $provider, DbObject $target) => $provider->snapshot($target, RevisionState::Draft)->blocks,
		);

		self::assertSame(['main' => [['id' => 'v2']]], $blocks);
		$staleDraftProp = $stale->getProperties()->get('blocks_draft');
		self::assertNotNull($staleDraftProp);
		self::assertSame(['main' => [['id' => 'v1']]], $staleDraftProp->getValue(), 'The previously managed copy is stale; the lock reloads a fresh one.');
	}

	public function testASecondWriterBlocksWhileTheTargetIsLocked(): void
	{
		$template = $this->createTemplate();
		$id = (int) $template->getId();

		$other = DriverManager::getConnection($this->connection->getParams());
		$other->beginTransaction();
		$other->fetchOne(sprintf('SELECT id FROM %s.object_identity WHERE id = :id FOR UPDATE', self::SCHEMA), ['id' => $id]);
		$this->connection->executeStatement("SET lock_timeout = '300ms'");

		try {
			self::getService(ContentTargetLock::class)->run('template', $id, static fn (): string => 'ran');
			self::fail('The lock callback ran although another transaction holds the target row.');
		} catch (DriverException $exception) {
			self::assertSame('55P03', $exception->getSQLState(), 'lock_not_available expected');
		} finally {
			$other->rollBack();
			$other->close();
			self::bootKernel();
			$this->entityManager = self::getService(EntityManagerInterface::class);
			$this->connection = $this->entityManager->getConnection();
		}
	}

	/** @param array<string,mixed>|null $draft */
	private function createTemplate(?array $draft = null): Template
	{
		$template = new Template();
		$template->setSiteId(self::SITE_A);
		$template->setCreatorId(0);
		$template->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$template->setProperties(new ArrayCollection());
		$template->setProperty('title', 'revision-test-'.bin2hex(random_bytes(3)));
		if (null !== $draft) {
			$template->setProperty('blocks_draft', $draft);
		}
		$this->entityManager->persist($template);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $template->getId();

		return $template;
	}

	private function createUser(string $label): User
	{
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable());
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'revision-'.strtolower($label).'-'.bin2hex(random_bytes(3)));
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		return $user;
	}

	/** @return array<string,list<array<string,mixed>>> */
	private function tree(string $marker): array
	{
		return ['main' => [['id' => 'c-'.$marker, 'type' => 'container', 'children' => [['id' => 't-'.$marker, 'type' => 'text']]]]];
	}

	/** @return list<array<string,mixed>> */
	private function revisionRows(int $targetId): array
	{
		return $this->connection->fetchAllAssociative(
			sprintf('SELECT site_id, kind, state, revision_number, author_id, author_label, blocks, settings FROM %s.content_revisions WHERE target_id = :id ORDER BY revision_number', self::SCHEMA),
			['id' => $targetId],
		);
	}
}
