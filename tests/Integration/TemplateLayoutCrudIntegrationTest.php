<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\TemplateResource;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\State\Processor\TemplateProcessor;
use iikiti\CMS\State\Provider\TemplateStateProvider;
use iikiti\CMS\Web\Template\TemplateLayoutCatalog;
use iikiti\CMS\Web\Template\TemplateValidator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class TemplateLayoutCrudIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tables;
	/** @var list<int> */
	private array $createdIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
		$this->tables = self::getContainer()->get(DatabaseTableNameResolver::class);
	}

	protected function tearDown(): void
	{
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		foreach (array_reverse($this->createdIds) as $id) {
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testTemplateLayoutCatalogAndValidator(): void
	{
		$catalog = self::getContainer()->get(TemplateLayoutCatalog::class);
		$validator = self::getContainer()->get(TemplateValidator::class);

		self::assertNotEmpty($catalog->layouts());
		self::assertTrue($catalog->hasLayout(Template::DEFAULT_LAYOUT));

		$errors = $validator->validate('Valid Title', 'nonexistent_layout', [], []);
		self::assertNotEmpty($errors);
		self::assertStringContainsString('Unknown layout', $errors[0]);
	}

	public function testTemplateProcessorCreatePreservesAssociativeBlockKeys(): void
	{
		self::getContainer()->get(SiteRegistry::class)->ensureInitialized();
		$site = new Site();
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($site, 1);
		SiteRegistry::pushSite($site);

		$processor = self::getContainer()->get(TemplateProcessor::class);
		$operation = new \ApiPlatform\Metadata\Post(name: 'admin_template_create');

		$resource = new TemplateResource(
			title: 'Landing Template',
			layout: Template::DEFAULT_LAYOUT,
			regions: [['id' => 'main', 'name' => 'Main', 'role' => 'main']],
			blocks: [
				'main' => [
					['id' => 'blk_1', 'type' => 'container', 'children' => [['id' => 't1', 'type' => 'text', 'content' => ['content' => '<p>Ok</p><script>xss()</script>']]]],
				],
			],
			assignments: [],
			settings: ['customKey' => 'preserved'],
		);

		/** @var TemplateResource $created */
		$created = $processor->process($resource, $operation);
		self::assertIsInt($created->id);
		$this->createdIds[] = $created->id;

		$this->entityManager->clear();
		$entity = $this->entityManager->find(Template::class, $created->id);
		self::assertInstanceOf(Template::class, $entity);
		self::assertArrayHasKey('main', $entity->getBlocks() ?? []);
		self::assertSame('<p>Ok</p>', $entity->getBlocks()['main'][0]['children'][0]['content']['content'] ?? null);
		self::assertSame(['customKey' => 'preserved'], $entity->getSettings());
	}

	public function testTemplateProcessorRejectsInvalidLayout(): void
	{
		self::getContainer()->get(SiteRegistry::class)->ensureInitialized();
		$site = new Site();
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($site, 1);
		SiteRegistry::pushSite($site);

		$processor = self::getContainer()->get(TemplateProcessor::class);
		$operation = new \ApiPlatform\Metadata\Post(name: 'admin_template_create');

		$this->expectException(BadRequestHttpException::class);
		$processor->process(new TemplateResource(title: 'Bad', layout: 'bogus_layout'), $operation);
	}

	public function testTemplateRepositoryFindBySiteWithPropertiesIncludesSiteAndGlobalTemplates(): void
	{
		self::getContainer()->get(SiteRegistry::class)->ensureInitialized();
		$site = new Site();
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($site, 1);
		SiteRegistry::pushSite($site);

		$processor = self::getContainer()->get(TemplateProcessor::class);
		$operation = new \ApiPlatform\Metadata\Post(name: 'admin_template_create');

		/** @var TemplateResource $siteCreated */
		$siteCreated = $processor->process(new TemplateResource(
			title: 'Site Scoped Template',
			layout: Template::DEFAULT_LAYOUT,
			regions: [['id' => 'main', 'name' => 'Main', 'role' => 'main']],
			assignments: [],
		), $operation);
		self::assertIsInt($siteCreated->id);
		$this->createdIds[] = $siteCreated->id;

		$globalTemplate = new Template();
		$globalTemplate->setProperties(new \Doctrine\Common\Collections\ArrayCollection());
		$globalTemplate->setSiteId(0);
		$globalTemplate->setCreatorId(0);
		$globalTemplate->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$globalTemplate->setIsPublished(true);
		$globalTemplate->setProperty('title', 'Global Template');
		$globalTemplate->setLayout(Template::DEFAULT_LAYOUT);
		$globalTemplate->setRegions([['id' => 'main', 'name' => 'Main', 'role' => 'main']]);
		$globalTemplate->setAssignments([]);
		$this->entityManager->persist($globalTemplate);
		$this->entityManager->flush();

		$globalId = $globalTemplate->getId();
		self::assertNotNull($globalId);
		$this->createdIds[] = (int) $globalId;

		$this->entityManager->clear();

		$repository = self::getContainer()->get(\iikiti\CMS\Repository\Object\TemplateRepository::class);
		$templates = $repository->findBySiteWithProperties($site);

		$returnedIds = array_map(static fn (Template $t): int => (int) $t->getId(), $templates);
		self::assertContains($siteCreated->id, $returnedIds);
		self::assertContains((int) $globalId, $returnedIds);

		$siteIndex = array_search($siteCreated->id, $returnedIds, true);
		$globalIndex = array_search((int) $globalId, $returnedIds, true);
		self::assertIsInt($siteIndex);
		self::assertIsInt($globalIndex);
		self::assertLessThan($globalIndex, $siteIndex);
	}

	public function testPublishedQueryBuilderOptionsAndAccessExtensionAvoidInlineValues(): void
	{
		$repository = self::getContainer()->get(\iikiti\CMS\Repository\Object\TemplateRepository::class);

		$publishedQb = $repository->createQueryBuilder('o', null, ['filterBySite' => false, 'filterByPublished' => true]);
		$publishedQuery = $publishedQb->getQuery();
		self::assertStringContainsString(':_pubPublished', $publishedQuery->getDQL());
		self::assertTrue($publishedQuery->getParameter('_pubPublished')?->getValue());

		$user = new \iikiti\CMS\Entity\Object\User();
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($user, 42);
		$accessQb = $repository->createQueryBuilder('o', null, ['filterBySite' => false, 'accessibleTo' => $user]);
		$accessQuery = $accessQb->getQuery();
		self::assertStringContainsString(':_accessPublished', $accessQuery->getDQL());
		self::assertTrue($accessQuery->getParameter('_accessPublished')?->getValue());

		$extension = self::getContainer()->get(\iikiti\CMS\Content\Publishing\PublishableObjectAccessExtension::class);
		$apiQb = $repository->createQueryBuilder('o', null, ['filterBySite' => false]);
		$extension->applyToCollection(
			$apiQb,
			new \ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator(),
			Template::class,
		);
		$apiQuery = $apiQb->getQuery();
		self::assertStringContainsString(':_apiPublished', $apiQuery->getDQL());
		self::assertTrue($apiQuery->getParameter('_apiPublished')?->getValue());
	}
}
