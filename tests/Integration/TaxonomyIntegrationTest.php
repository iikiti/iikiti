<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Web\BlockEditor\Query\ObjectsQuerySource;
use iikiti\CMS\Web\BlockEditor\Query\QueryDefinition;
use iikiti\CMS\Web\BlockEditor\Query\TaxonomyQueryFieldFunction;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\CMS\Web\Template\Rule\TaxonomyTermRule;
use iikiti\CMS\Web\Template\TemplateResolutionContext;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;

final class TaxonomyIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tables;
	/** @var list<int> */
	private array $createdIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
		$this->tables = self::getService(DatabaseTableNameResolver::class);
		self::getService(PublishedContentContext::class)->reset();
		$this->connection->beginTransaction();
	}

	protected function tearDown(): void
	{
		self::getService(PublishedContentContext::class)->reset();
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		foreach (array_reverse($this->createdIds) as $id) {
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id OR term_id = :id OR taxonomy_id = :id', $this->tables->resolve('object_taxonomy_terms')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE term_id = :id OR taxonomy_id = :id', $this->tables->resolve('taxonomy_term_slug_registry')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE taxonomy_id = :id', $this->tables->resolve('taxonomy_slug_registry')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
		}
		parent::tearDown();
	}

	public function testHierarchicalTaxonomyTermAssignmentQueryAndTemplateRule(): void
	{
		$service = self::getService(TaxonomyService::class);
		$querySource = self::getService(ObjectsQuerySource::class);
		$fn = self::getService(TaxonomyQueryFieldFunction::class);
		$rule = self::getService(TaxonomyTermRule::class);

		$user = new User();
		$user->setSiteId(1);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'tax-user-'.bin2hex(random_bytes(3)));
		$user->setProperty('emails', ['tax@example.com']);
		$user->setProperty('password', '!invalid');
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		$taxSlug = 'cat-'.bin2hex(random_bytes(3));
		$tax = $service->createTaxonomy(1, 'Categories', $taxSlug, true, ['page'], $user);
		$this->createdIds[] = (int) $tax->getId();

		$news = $service->createTerm($tax, 'News', 'news', null, 0, $user);
		$this->createdIds[] = (int) $news->getId();
		$tech = $service->createTerm($tax, 'Tech', 'tech', (int) $news->getId(), 0, $user);
		$this->createdIds[] = (int) $tech->getId();
		self::assertSame('news/tech', $tech->getTermPath());

		$page = new Page();
		$page->setSiteId(1);
		$page->setCreatorId(0);
		$page->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'Tech Article');
		$page->setProperty('slug', 'tech-article-'.bin2hex(random_bytes(3)));
		$this->entityManager->persist($page);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $page->getId();

		$service->assignTermsToObject($page, [(int) $tech->getId()]);
		self::assertSame([(int) $tech->getId()], $service->getTermIdsForObject((int) $page->getId()));
		self::assertSame('Tech', $fn->value($page, 'taxonomy', [$taxSlug]));
		self::assertTrue($rule->matches(['term_id' => (int) $tech->getId()], new TemplateResolutionContext(object: $page)));

		// Query with descendants_of 'news' finds page tagged with 'tech'
		$results = $querySource->execute(QueryDefinition::fromArray([
			'source' => 'objects',
			'objectType' => 'page',
			'filters' => [
				['field' => 'taxonomy:'.$taxSlug, 'op' => 'descendants_of', 'value' => 'news'],
			],
			'limit' => 10,
		]), 1);
		$resultIds = array_map(static fn ($o): int => (int) $o->getId(), $results);
		self::assertContains((int) $page->getId(), $resultIds);

		// Negated taxonomy filter (`not_in`) excludes tagged page and preserves untagged pages
		$otherPage = new Page();
		$otherPage->setSiteId(1);
		$otherPage->setCreatorId(0);
		$otherPage->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$otherPage->setProperties(new ArrayCollection());
		$otherPage->setProperty('title', 'Untagged Page');
		$otherPage->setProperty('slug', 'untagged-'.bin2hex(random_bytes(3)));
		$this->entityManager->persist($otherPage);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $otherPage->getId();

		$negResults = $querySource->execute(QueryDefinition::fromArray([
			'source' => 'objects',
			'objectType' => 'page',
			'filters' => [
				['field' => 'taxonomy:'.$taxSlug, 'op' => 'not_in', 'value' => ['tech']],
			],
			'limit' => 50,
		]), 1);
		$negIds = array_map(static fn ($o): int => (int) $o->getId(), $negResults);
		self::assertNotContains((int) $page->getId(), $negIds);
		self::assertContains((int) $otherPage->getId(), $negIds);

		// Enforces Taxonomy::$objectTypes restriction
		$restrictedTax = $service->createTaxonomy(1, 'Custom Only', 'cust-'.bin2hex(random_bytes(3)), false, ['ct_article'], $user);
		$this->createdIds[] = (int) $restrictedTax->getId();
		$restrictedTerm = $service->createTerm($restrictedTax, 'OnlyArticle', 'only-art', null, 0, $user);
		$this->createdIds[] = (int) $restrictedTerm->getId();

		$this->expectException(\InvalidArgumentException::class);
		$service->assignTermsToObject($page, [(int) $restrictedTerm->getId()]);
	}
}
