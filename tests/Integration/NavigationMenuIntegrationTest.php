<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Edge\CacheTagInvalidationResolver;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Web\Delivery\NavigationDeliveryBlockSerializer;
use iikiti\CMS\Web\Navigation\NavigationMenuItemType;
use iikiti\CMS\Web\Navigation\NavigationMenuResolver;
use iikiti\CMS\Web\Navigation\NavigationMenuService;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class NavigationMenuIntegrationTest extends KernelTestCase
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
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE menu_id = :id', $this->tables->resolve('navigation_menu_location_registry')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE menu_id = :id', $this->tables->resolve('navigation_menu_slug_registry')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
		}
		parent::tearDown();
	}

	public function testMenuCrudUniquenessHierarchyReorderAndDeleteModes(): void
	{
		$service = self::getService(NavigationMenuService::class);
		$user = $this->createTestUser(1);

		$slug = 'main-nav-'.bin2hex(random_bytes(3));
		$location = 'primary-'.bin2hex(random_bytes(3));
		$menu = $service->createMenu(1, 'Main Navigation', $slug, $location, 4, 'Primary site menu', $user);
		$this->createdIds[] = (int) $menu->getId();

		// Duplicate slug in same site throws 409 DomainException.
		try {
			$service->createMenu(1, 'Duplicate', $slug, null, 4, '', $user);
			self::fail('Expected DomainException on duplicate menu slug.');
		} catch (\DomainException $e) {
			self::assertSame(409, $e->getCode());
		}

		// Duplicate location in same site throws 409 DomainException.
		try {
			$service->createMenu(1, 'Duplicate Loc', $slug.'-2', $location, 4, '', $user);
			self::fail('Expected DomainException on duplicate menu location.');
		} catch (\DomainException $e) {
			self::assertSame(409, $e->getCode());
		}

		// Create parent & child items.
		$parent = $service->createItem($menu, [
			'itemType' => NavigationMenuItemType::CUSTOM_URL->value,
			'label' => 'Docs',
			'url' => '/docs',
			'position' => 0,
		], $user);
		$this->createdIds[] = (int) $parent->getId();

		$child = $service->createItem($menu, [
			'itemType' => NavigationMenuItemType::CUSTOM_URL->value,
			'label' => 'Getting Started',
			'url' => '/docs/start',
			'parentId' => (int) $parent->getId(),
			'position' => 0,
		], $user);
		$this->createdIds[] = (int) $child->getId();

		// Cycle detection in reorderItems.
		try {
			$service->reorderItems($menu, [
				['id' => (int) $parent->getId(), 'parentId' => (int) $child->getId(), 'position' => 0],
			]);
			self::fail('Expected InvalidArgumentException on hierarchy cycle.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('Cycle', $e->getMessage());
		}

		// Default deleteItem rejects when item has children.
		try {
			$service->deleteItem($menu, $parent, 'reject');
			self::fail('Expected DomainException when deleting item with children in reject mode.');
		} catch (\DomainException $e) {
			self::assertSame(409, $e->getCode());
		}

		// Reparent mode promotes child to top-level.
		$service->deleteItem($menu, $parent, 'reparent');
		$this->entityManager->refresh($child);
		self::assertNull($child->getParentId());

		// Changing itemType without required fields is rejected.
		try {
			$service->updateItem($menu, $child, ['itemType' => NavigationMenuItemType::OBJECT->value]);
			self::fail('Expected InvalidArgumentException when switching itemType to object without targetId.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('targetId', $e->getMessage());
		}

		// Deleting menu cleans registries so slug/location can be immediately reused.
		$service->deleteMenu($menu);
		$recreated = $service->createMenu(1, ['translations' => ['en' => 'Recreated Main']], $slug, $location, 4, '', $user);
		$this->createdIds[] = (int) $recreated->getId();
		self::assertSame('Recreated Main', $recreated->getName());
	}

	public function testResolverFiltersUnpublishedAppliesVisibilityAndExpandsDynamicTrees(): void
	{
		$service = self::getService(NavigationMenuService::class);
		$resolver = self::getService(NavigationMenuResolver::class);
		$taxService = self::getService(TaxonomyService::class);
		$user = $this->createTestUser(1);

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$site->setProperties(new ArrayCollection());
		$this->entityManager->persist($site);
		$this->entityManager->flush();
		$siteId = (int) $site->getId();
		$this->createdIds[] = $siteId;

		$publishedPage = $this->createPage($siteId, 'About Us', 'about', true, 0);
		$draftPage = $this->createPage($siteId, 'Secret Draft', 'secret-draft', false, 1);

		$taxSlug = 'topics-'.bin2hex(random_bytes(3));
		$tax = $taxService->createTaxonomy($siteId, 'Topics', $taxSlug, true, ['page'], $user);
		$this->createdIds[] = (int) $tax->getId();
		$term = $taxService->createTerm($tax, 'Engineering', 'engineering', null, 0, $user);
		$this->createdIds[] = (int) $term->getId();

		$menuSlug = 'header-'.bin2hex(random_bytes(3));
		$menu = $service->createMenu($siteId, 'Header', $menuSlug, 'primary', 4, '', $user);
		$this->createdIds[] = (int) $menu->getId();

		$item1 = $service->createItem($menu, [
			'itemType' => NavigationMenuItemType::OBJECT->value,
			'targetId' => (int) $publishedPage->getId(),
			'position' => 0,
		], $user);
		$this->createdIds[] = (int) $item1->getId();

		$item2 = $service->createItem($menu, [
			'itemType' => NavigationMenuItemType::OBJECT->value,
			'targetId' => (int) $draftPage->getId(),
			'position' => 1,
		], $user);
		$this->createdIds[] = (int) $item2->getId();

		$item3 = $service->createItem($menu, [
			'itemType' => NavigationMenuItemType::CUSTOM_URL->value,
			'label' => 'Member Portal',
			'url' => '/portal',
			'position' => 2,
			'options' => ['visibility' => 'authenticated'],
		], $user);
		$this->createdIds[] = (int) $item3->getId();

		$item4 = $service->createItem($menu, [
			'itemType' => NavigationMenuItemType::TAXONOMY_TERMS->value,
			'targetId' => (int) $tax->getId(),
			'position' => 3,
			'options' => ['maxDepth' => 2, 'maxItems' => 10, 'urlPattern' => '/topics/{term_path}'],
		], $user);
		$this->createdIds[] = (int) $item4->getId();

		// Public resolution omits draft page and authenticated-only item, expands taxonomy term, marks active & personalized.
		$resolved = $resolver->resolveByLocation('primary', $site, null, null, '/about', null, true);
		self::assertNotNull($resolved);
		self::assertTrue($resolved->isPersonalized);
		self::assertCount(2, $resolved->items);
		self::assertSame('About Us', $resolved->items[0]->label);
		self::assertSame('/about', $resolved->items[0]->url);
		self::assertTrue($resolved->items[0]->active);
		self::assertSame('Engineering', $resolved->items[1]->label);
		self::assertSame('/topics/engineering', $resolved->items[1]->url);
		self::assertContains('obj_'.(int) $menu->getId(), $resolved->cacheTags);
		self::assertContains('list_'.$siteId.'_menu', $resolved->cacheTags);

		// CacheTagInvalidationResolver emits obj_<menuId> when a NavigationMenuItem changes.
		$invalidation = (new CacheTagInvalidationResolver())->resolve([], [$item1], []);
		self::assertArrayHasKey($siteId, $invalidation['tagsBySite']);
		self::assertContains('obj_'.(int) $menu->getId(), $invalidation['tagsBySite'][$siteId]);
		self::assertContains('list_'.$siteId.'_menu', $invalidation['tagsBySite'][$siteId]);

		// NavigationDeliveryBlockSerializer allowlists only declared props.
		$serializer = new NavigationDeliveryBlockSerializer();
		$serialized = $serializer->serializeProps([
			'content' => ['menuSlug' => $menuSlug, 'location' => 'primary', 'orientation' => 'vertical', 'maxDepth' => 99, 'secret' => 'drop-me'],
		], null);
		self::assertSame($menuSlug, $serialized['menuSlug']);
		self::assertSame('vertical', $serialized['orientation']);
		self::assertSame(6, $serialized['maxDepth']);
		self::assertArrayNotHasKey('secret', $serialized);
	}

	private function createTestUser(int $siteId): User
	{
		$user = new User();
		$user->setSiteId($siteId);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'nav-user-'.bin2hex(random_bytes(3)));
		$user->setProperty('emails', ['nav@example.com']);
		$user->setProperty('password', '!invalid');
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		return $user;
	}

	private function createPage(int $siteId, string $title, string $path, bool $published, int $position): Page
	{
		$page = new Page();
		$page->setSiteId($siteId);
		$page->setCreatorId(0);
		$page->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', $title);
		$page->setProperty('slug', $path);
		$page->setPagePath($path);
		$page->setPosition($position);
		$page->setIsPublished($published);
		$page->setPublishState($published ? 'published' : 'draft');
		$this->entityManager->persist($page);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $page->getId();

		return $page;
	}
}
