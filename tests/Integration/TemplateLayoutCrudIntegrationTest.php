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
}
