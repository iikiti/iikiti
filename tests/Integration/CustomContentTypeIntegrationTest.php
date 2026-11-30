<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use iikiti\CMS\Web\Routing\PublicContentRouteResolver;
use iikiti\CMS\Web\Template\Rule\ObjectTypeRule;
use iikiti\CMS\Web\Template\TemplateResolutionContext;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CustomContentTypeIntegrationTest extends KernelTestCase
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
		self::getContainer()->get(PublishedContentContext::class)->reset();
		$this->connection->beginTransaction();
	}

	protected function tearDown(): void
	{
		self::getContainer()->get(PublishedContentContext::class)->reset();
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		foreach (array_reverse($this->createdIds) as $id) {
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE entry_id = :id', $this->tables->resolve('custom_content_route_paths')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE content_type_id = :id', $this->tables->resolve('content_type_slug_registry')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testValidatorRejectsReDoSAndOversizedPayloadsAndSanitizesRichText(): void
	{
		$validator = self::getContainer()->get(CustomContentEntryValidator::class);

		// Valid schema
		$schema = $validator->validateAndNormalizeSchema([
			['name' => 'summary', 'label' => 'Summary', 'type' => 'richtext', 'required' => true, 'localized' => true],
			['name' => 'code', 'label' => 'Code', 'type' => 'text', 'pattern' => '^[A-Z]{2,4}$'],
		]);
		self::assertCount(2, $schema);

		// Reject ReDoS nested quantifier
		try {
			$validator->validateAndNormalizeSchema([
				['name' => 'bad', 'label' => 'Bad', 'type' => 'text', 'pattern' => '(a+)+$'],
			]);
			self::fail('Expected ReDoS regex rejection');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('unsafe nested quantifiers', $e->getMessage());
		}

		// Sanitize richtext field value
		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setSlug('case_study');
		$ct->setFieldSchema($schema);

		$cleaned = $validator->validateAndSanitizeEntryValues($ct, [
			'summary' => '<p>Hello</p><script>alert(1)</script>',
			'code' => 'AB',
		]);
		self::assertSame('<p>Hello</p>', $cleaned['summary']);

		// Reject oversized (>512 KiB) payload
		$this->expectException(\InvalidArgumentException::class);
		$validator->validateAndSanitizeEntryValues($ct, ['summary' => str_repeat('x', 530_000)]);
	}

	public function testDynamicPropertyRegistryEntryRoutingAndObjectTypeRule(): void
	{
		$tableNames = self::getContainer()->get(DatabaseTableNameResolver::class);
		$registry = self::getContainer()->get(ObjectPropertyDefinitionRegistry::class);
		$routeResolver = self::getContainer()->get(PublicContentRouteResolver::class);
		$rule = new ObjectTypeRule();

		$ctSlug = 'study_'.bin2hex(random_bytes(3));
		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setSiteId(1);
		$ct->setCreatorId(0);
		$ct->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$ct->setSlug($ctSlug);
		$ct->setLabel('Case Study');
		$ct->setPluralLabel('Case Studies');
		$ct->setHasPublicRoutes(true);
		$ct->setRoutePrefix($ctSlug);
		$ct->setFieldSchema([
			['name' => 'summary', 'label' => 'Summary', 'type' => 'textarea', 'localized' => true, 'searchable' => true],
		]);
		$this->entityManager->persist($ct);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $ct->getId();

		$this->connection->executeStatement(
			$tableNames->qualifySql('INSERT INTO content_type_slug_registry (content_type_id, site_id, slug) VALUES (:ctId, :siteId, :slug)'),
			['ctId' => (int) $ct->getId(), 'siteId' => 1, 'slug' => $ctSlug],
		);

		$registry->reset();
		$propDef = $registry->get('ct_'.$ctSlug, 'summary');
		self::assertNotNull($propDef);
		self::assertTrue($propDef->allowAnyLocale);

		$entry = new CustomContentEntry();
		$entry->setProperties(new ArrayCollection());
		$entry->setSiteId(1);
		$entry->setCreatorId(0);
		$entry->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$entry->setContentTypeSlug($ctSlug);
		$entry->setSlug('acme');
		$entry->setTitle('Acme Corp');
		$entry->setPath($ctSlug.'/acme');
		$this->entityManager->persist($entry);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $entry->getId();

		$this->connection->executeStatement(
			$tableNames->qualifySql('INSERT INTO custom_content_route_paths (site_id, entry_id, path) VALUES (:siteId, :entryId, :path)'),
			['siteId' => 1, 'entryId' => (int) $entry->getId(), 'path' => $ctSlug.'/acme'],
		);

		self::assertTrue($rule->matches(['type' => 'ct_'.$ctSlug], new TemplateResolutionContext(object: $entry)));

		$site = new Site();
		$site->setProperties(new ArrayCollection());
		(new \ReflectionProperty($site, 'id'))->setValue($site, 1);
		$stack = new \SplStack();
		$stack->push($site);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, $stack);
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, true);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, true);

		$resolved = $routeResolver->resolve($ctSlug.'/acme');
		self::assertInstanceOf(CustomContentEntry::class, $resolved);
		self::assertSame((int) $entry->getId(), (int) $resolved->getId());

		// Validate all 15 supported field types in CustomContentEntryValidator
		/** @var \iikiti\CMS\Web\CustomContent\CustomContentEntryValidator $validator */
		$validator = self::getContainer()->get(\iikiti\CMS\Web\CustomContent\CustomContentEntryValidator::class);
		$allFieldsCt = new ContentTypeDefinition();
		$allFieldsCt->setProperties(new ArrayCollection());
		$allFieldsCt->setSiteId(1);
		$allFieldsCt->setCreatorId(0);
		$allFieldsCt->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$allFieldsCt->setSlug('all_'.bin2hex(random_bytes(3)));
		$allFieldsCt->setLabel('All Fields');
		$allFieldsCt->setPluralLabel('All Fields');
		$allFieldsCt->setFieldSchema([
			['name' => 'f_text', 'label' => 'Text', 'type' => 'text'],
			['name' => 'f_textarea', 'label' => 'Textarea', 'type' => 'textarea'],
			['name' => 'f_richtext', 'label' => 'RichText', 'type' => 'richtext'],
			['name' => 'f_number', 'label' => 'Number', 'type' => 'number'],
			['name' => 'f_boolean', 'label' => 'Boolean', 'type' => 'boolean'],
			['name' => 'f_date', 'label' => 'Date', 'type' => 'date'],
			['name' => 'f_datetime', 'label' => 'Datetime', 'type' => 'datetime'],
			['name' => 'f_email', 'label' => 'Email', 'type' => 'email'],
			['name' => 'f_url', 'label' => 'URL', 'type' => 'url'],
			['name' => 'f_select', 'label' => 'Select', 'type' => 'select', 'options' => ['a', 'b']],
			['name' => 'f_multiselect', 'label' => 'Multiselect', 'type' => 'multiselect', 'options' => ['x', 'y']],
			['name' => 'f_relation', 'label' => 'Relation', 'type' => 'relation'],
			['name' => 'f_json', 'label' => 'JSON', 'type' => 'json'],
		]);
		$cleaned = $validator->validateAndSanitizeEntryValues($allFieldsCt, [
			'f_text' => 'hello',
			'f_textarea' => 'world',
			'f_richtext' => '<p>hi</p><script>alert(1)</script>',
			'f_number' => 42.5,
			'f_boolean' => true,
			'f_date' => '2026-11-29',
			'f_datetime' => '2026-11-29T12:00:00Z',
			'f_email' => 'dev@example.com',
			'f_url' => 'https://example.com/docs',
			'f_select' => 'a',
			'f_multiselect' => ['x', 'y'],
			'f_relation' => [(int) $entry->getId()],
			'f_json' => ['k' => 'v'],
		], 1);
		self::assertStringNotContainsString('<script', (string) $cleaned['f_richtext']);
		self::assertSame(['x', 'y'], $cleaned['f_multiselect']);
		self::assertSame([(int) $entry->getId()], $cleaned['f_relation']);
		self::assertSame(['k' => 'v'], $cleaned['f_json']);
	}
}
