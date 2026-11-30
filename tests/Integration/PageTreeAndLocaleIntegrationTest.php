<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Web\BlockEditor\Workflow\DraftPublishWorkflow;
use iikiti\CMS\Web\Page\PagePathManager;
use iikiti\CMS\Web\Routing\PublicContentRouteResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;

final class PageTreeAndLocaleIntegrationTest extends KernelTestCase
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
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE page_id = :id', $this->tables->resolve('page_route_paths')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testHierarchyPathSyncReparentCascadeAndReservedPrefixes(): void
	{
		$pathManager = self::getService(PagePathManager::class);

		$parent = $this->createPage(1, 'Docs', 'docs-'.bin2hex(random_bytes(3)));
		$pathManager->syncPageAndDescendants($parent);
		$parentSlug = (string) $parent->getSlug();
		self::assertSame($parentSlug, $parent->getPagePath());

		$child = $this->createPage(1, 'Getting Started', 'getting-started', (int) $parent->getId());
		$pathManager->syncPageAndDescendants($child);
		self::assertSame($parentSlug.'/getting-started', $child->getPagePath());

		// Rename parent slug and verify child path cascades automatically
		$newParentSlug = 'guides-'.bin2hex(random_bytes(3));
		$parent->setProperty('slug', $newParentSlug);
		$pathManager->syncPageAndDescendants($parent);
		$this->entityManager->clear();
		$reloadedChild = $this->entityManager->find(Page::class, (int) $child->getId());
		self::assertSame($newParentSlug.'/getting-started', $reloadedChild?->getPagePath());

		// Reject reserved prefix
		$reserved = $this->createPage(1, 'Admin Spoof', 'admin');
		$this->expectException(\InvalidArgumentException::class);
		$pathManager->syncPageAndDescendants($reserved);
	}

	public function testSitemapBatchPrefersPagePathAndLocalizedVariantsSave(): void
	{
		$pathManager = self::getService(PagePathManager::class);
		$pagesRepo = self::getService(PageRepository::class);
		$workflow = self::getService(DraftPublishWorkflow::class);

		$parent = $this->createPage(1, 'Blog', 'blog-'.bin2hex(random_bytes(3)));
		$pathManager->syncPageAndDescendants($parent);
		$child = $this->createPage(1, 'Hello', 'hello-'.bin2hex(random_bytes(3)), (int) $parent->getId());
		$child->setIsPublished(true);
		$child->setPublishState('published');
		$pathManager->syncPageAndDescendants($child);

		$batch = $pagesRepo->findSitemapBatchForSite(1, (int) $child->getId() - 1, 50);
		$found = null;
		foreach ($batch as $row) {
			if ($row['id'] === (int) $child->getId()) {
				$found = $row;
				break;
			}
		}
		self::assertNotNull($found);
		self::assertSame($child->getPagePath(), $found['slug']);

		// Localized variant save + publish
		$user = new User();
		$user->setSiteId(1);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'loc-user-'.bin2hex(random_bytes(3)));
		$user->setProperty('emails', ['loc@example.com']);
		$user->setProperty('password', '!invalid');
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		$frTree = ['main' => [['id' => 'blk_fr', 'type' => 'container', 'children' => [['id' => 'h_fr', 'type' => 'heading', 'content' => ['text' => 'Bonjour']]]]]];
		$saveRes = $workflow->saveForLocale('object', (int) $child->getId(), $frTree, null, $user, 'fr-FR');
		self::assertTrue($saveRes['ok']);
		$workflow->publishForLocale('object', (int) $child->getId(), $user, 'fr-FR');

		$this->entityManager->clear();
		$reloaded = $this->entityManager->find(Page::class, (int) $child->getId());
		self::assertInstanceOf(Page::class, $reloaded);
		self::assertSame(['fr-FR'], $reloaded->getLocalizedVariants());
		self::assertSame('Bonjour', $reloaded->getDynamicBlocksForLocale('fr-FR', false)['main'][0]['children'][0]['content']['text'] ?? null);
	}

	private function createPage(int $siteId, string $title, string $slug, ?int $parentId = null): Page
	{
		$p = new Page();
		$p->setSiteId($siteId);
		$p->setCreatorId(0);
		$p->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$p->setProperties(new ArrayCollection());
		$p->setProperty('title', $title);
		$p->setProperty('slug', $slug);
		$p->setParentId($parentId);
		$this->entityManager->persist($p);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $p->getId();

		return $p;
	}
}
