<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockUsageIndexer;
use iikiti\CMS\Web\Routing\PublicContentRouteResolver;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class Phase1To6SecurityAndApiTest extends WebTestCase
{
	use ContainerServiceTrait;

	private KernelBrowser $client;
	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tables;
	/** @var list<int> */
	private array $createdIds = [];
	/** @var list<int> */
	private array $createdSiteIds = [];

	protected function setUp(): void
	{
		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
		$this->tables = self::getService(DatabaseTableNameResolver::class);
		self::getService(PublishedContentContext::class)->reset();
	}

	protected function tearDown(): void
	{
		self::getService(PublishedContentContext::class)->reset();
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		if ([] !== $this->createdSiteIds) {
			$siteList = implode(',', array_map('intval', $this->createdSiteIds));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id IN (%s)', $this->tables->resolve('content_publishing_states'), $siteList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id IN (%s)', $this->tables->resolve('workflow_instances'), $siteList));
		}
		if ([] !== $this->createdIds) {
			$idList = implode(',', array_map('intval', $this->createdIds));
			$strIdList = implode(',', array_map(static fn (int $id): string => "'".$id."'", $this->createdIds));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE target_id IN (%s)', $this->tables->resolve('content_revision_heads'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id IN (%s) OR term_id IN (%s) OR taxonomy_id IN (%s)', $this->tables->resolve('object_taxonomy_terms'), $idList, $idList, $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE term_id IN (%s) OR taxonomy_id IN (%s)', $this->tables->resolve('taxonomy_term_slug_registry'), $idList, $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE taxonomy_id IN (%s)', $this->tables->resolve('taxonomy_slug_registry'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE entry_id IN (%s)', $this->tables->resolve('custom_content_route_paths'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE content_type_id IN (%s)', $this->tables->resolve('content_type_slug_registry'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE page_id IN (%s)', $this->tables->resolve('page_route_paths'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE reusable_block_id IN (%s) OR context_id IN (%s)', $this->tables->resolve('reusable_block_usages'), $idList, $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE subject_id IN (%s)', $this->tables->resolve('workflow_instances'), $strIdList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id IN (%s)', $this->tables->resolve('content_publishing_states'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE user_id IN (%s) OR object_id IN (%s)', $this->tables->resolve('audit_log_entries'), $idList, $idList));
			foreach (array_reverse($this->createdIds) as $id) {
				$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
				$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
			}
		}
		if ([] !== $this->createdSiteIds) {
			TestPartitionManager::dropSitePartitions($this->connection, $this->tables, $this->createdSiteIds);
		}
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testRbacTaxonomiesAndContentTypes(): void
	{
		[$siteAId, $hostA] = $this->createSiteWithApp('site-a');
		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('sec-admin-a', ['ROLE_ADMIN'], $siteAId);
		[$siteAEditor, $siteAEditorToken] = $this->createUserWithToken('sec-editor-a', ['ROLE_EDITOR'], $siteAId);
		$this->entityManager->clear();

		// 1. ROLE_EDITOR RBAC verification for Taxonomies & Custom Content Types (Versions 050000 & 060000)
		$this->jsonRequest('POST', '/api/admin/taxonomies', $hostA, $siteAEditorToken, [
			'label' => 'Categories '.bin2hex(random_bytes(2)),
			'hierarchical' => true,
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$taxPayload = $this->decodeJson();
		$taxId = (int) $taxPayload['id'];
		$this->createdIds[] = $taxId;

		$this->jsonRequest('POST', '/api/admin/taxonomies/'.$taxId.'/terms', $hostA, $siteAEditorToken, [
			'name' => 'News',
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$termId = (int) $this->decodeJson()['id'];
		$this->createdIds[] = $termId;

		$this->jsonRequest('GET', '/api/admin/taxonomies/'.$taxId.'/terms', $hostA, $siteAEditorToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		self::assertCount(1, $this->decodeJson()['items'] ?? []);

		$typeSlug = 'art_'.bin2hex(random_bytes(3));
		$this->jsonRequest('POST', '/api/admin/content-types', $hostA, $siteAAdminToken, [
			'label' => 'Article '.bin2hex(random_bytes(2)),
			'slug' => $typeSlug,
			'routePrefix' => '',
			'fields' => [
				['name' => 'body', 'label' => 'Body', 'type' => 'richtext', 'required' => true, 'localized' => true],
			],
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$ctId = (int) $this->decodeJson()['id'];
		$this->createdIds[] = $ctId;

		$this->jsonRequest('POST', '/api/admin/content-entries/'.$typeSlug, $hostA, $siteAEditorToken, [
			'title' => 'First Article',
			'slug' => '',
			'values' => [
				'body' => ['en-US' => '<p>Safe</p><script>alert(1)</script><b onclick="evil()">Bold</b>'],
			],
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$entryId = (int) $this->decodeJson()['id'];
		$this->createdIds[] = $entryId;

		$this->jsonRequest('PUT', '/api/admin/content-entries/'.$typeSlug.'/'.$entryId, $hostA, $siteAEditorToken, [
			'title' => 'Updated Article',
			'values' => [
				'body' => ['en-US' => '<p>Updated</p><script>bad()</script>'],
			],
		]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->entityManager->clear();
		$savedEntry = self::getService(CustomContentEntryRepository::class)->find($entryId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		self::assertNotNull($savedEntry);
		$savedBody = (string) ($savedEntry->getProperties()->get('body')?->getValue()['en-US'] ?? '');
		self::assertStringNotContainsString('<script', $savedBody);
		self::assertStringContainsString('<p>Updated</p>', $savedBody);

		// Invalid JSON on term assignment returns 400; valid assignment succeeds; deleting taxonomy cascades terms
		$this->client->request('PUT', '/api/admin/objects/'.$entryId.'/terms', [], [], [
			'HTTP_HOST' => $hostA,
			'HTTP_X_AUTH_TOKEN' => $siteAEditorToken,
			'CONTENT_TYPE' => 'application/json',
		], '{bad-json');
		self::assertSame(400, $this->client->getResponse()->getStatusCode());

		$this->jsonRequest('PUT', '/api/admin/objects/'.$entryId.'/terms', $hostA, $siteAEditorToken, [
			'termIds' => [$termId],
		]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->jsonRequest('DELETE', '/api/admin/taxonomies/'.$taxId, $hostA, $siteAAdminToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$remainingTerms = (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s WHERE taxonomy_id = :tid', $this->tables->resolve('taxonomy_term_slug_registry')),
			['tid' => $taxId],
		);
		self::assertSame(0, $remainingTerms);
	}

	public function testCrossSiteTenantIsolation(): void
	{
		[$siteAId, $hostA] = $this->createSiteWithApp('site-iso-a');
		[$siteBId, $hostB] = $this->createSiteWithApp('site-iso-b');
		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('sec-iso-admin-a', ['ROLE_ADMIN'], $siteAId);
		[$siteAEditor, $siteAEditorToken] = $this->createUserWithToken('sec-iso-editor-a', ['ROLE_EDITOR'], $siteAId);
		$this->entityManager->clear();

		// 2. Cross-site tenant isolation
		$pageA = $this->createPage($siteAId, 'Page A', 'page-a-'.bin2hex(random_bytes(3)));
		$pageB = $this->createPage($siteBId, 'Page B', 'page-b-'.bin2hex(random_bytes(3)));
		$templateB = $this->createTemplate($siteBId, 'Template B');

		// Site A admin cannot save Site B's page in EditorStateController
		$this->jsonRequest('POST', '/api/editor/save', $hostA, $siteAAdminToken, [
			'contextType' => 'object',
			'contextId' => (int) $pageB->getId(),
			'tree' => ['main' => [['id' => 'blk_1', 'type' => 'container', 'children' => []]]],
		]);
		self::assertSame(403, $this->client->getResponse()->getStatusCode());
		$crossSiteSave = $this->decodeJson();
		self::assertFalse($crossSiteSave['ok'] ?? true);
		self::assertStringContainsString('Forbidden', (string) ($crossSiteSave['error'] ?? ''));

		// Site A admin receives 404 for Site B's room in EditorRoomController, and 400 on invalid locale
		$this->jsonRequest('POST', '/api/editor/room/object/'.$pageB->getId(), $hostA, $siteAAdminToken, []);
		self::assertSame(404, $this->client->getResponse()->getStatusCode());

		$this->jsonRequest('POST', '/api/editor/room/object/'.$pageA->getId(), $hostA, $siteAAdminToken, [
			'locale' => 'invalid locale!!',
		]);
		self::assertSame(400, $this->client->getResponse()->getStatusCode(), substr(strip_tags((string) $this->client->getResponse()->getContent()), 0, 500));

		// Site A admin cannot assign Site B's templateId when creating a Page
		$this->jsonRequest('POST', '/api/admin/pages', $hostA, $siteAAdminToken, [
			'title' => 'Cross Site Template Page',
			'templateId' => (int) $templateB->getId(),
		]);
		self::assertSame(400, $this->client->getResponse()->getStatusCode());

		// ReusableBlock usages endpoint filters out Site B usages for non-global Site A admin
		$globalBlock = $this->createGlobalReusableBlock();
		$blockId = (int) $globalBlock->getId();
		$pageA = $this->entityManager->find(Page::class, (int) $pageA->getId());
		$pageB = $this->entityManager->find(Page::class, (int) $pageB->getId());
		self::assertInstanceOf(Page::class, $pageA);
		self::assertInstanceOf(Page::class, $pageB);
		$pageA->setProperty('dynamic_blocks', ['main' => [['id' => 'blk_c1', 'type' => 'container', 'children' => [['id' => 'blk_s1', 'type' => 'synced_component', 'content' => ['componentId' => $blockId]]]]]]);
		$pageB->setProperty('dynamic_blocks', ['main' => [['id' => 'blk_c2', 'type' => 'container', 'children' => [['id' => 'blk_s2', 'type' => 'synced_component', 'content' => ['componentId' => $blockId]]]]]]);
		$this->entityManager->flush();
		$indexer = self::getService(ReusableBlockUsageIndexer::class);
		$indexer->reindexContext('page', (int) $pageA->getId());
		$indexer->reindexContext('page', (int) $pageB->getId());

		$this->jsonRequest('GET', '/api/admin/reusable-blocks/'.$blockId.'/usages', $hostA, $siteAAdminToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$usagesData = $this->decodeJson();
		self::assertCount(1, $usagesData['items'] ?? []);
		self::assertSame((int) $pageA->getId(), $usagesData['items'][0]['contextId'] ?? 0);

		// ReusableBlock publish/unpublish endpoints enforce editorial workflow & invalidate cache
		$this->jsonRequest('POST', '/api/admin/reusable-blocks', $hostA, $siteAAdminToken, [
			'title' => 'Hero CTA',
			'kind' => ReusableBlock::KIND_SYNCED,
			'nodes' => [['id' => 'blk_h', 'type' => 'container', 'children' => []]],
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$siteBlockId = (int) ($this->decodeJson()['id'] ?? 0);
		$this->createdIds[] = $siteBlockId;

		$this->jsonRequest('POST', '/api/admin/reusable-blocks/'.$siteBlockId.'/publish', $hostA, $siteAAdminToken);
		self::assertSame(409, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->jsonRequest('POST', '/api/content/publishing/reusableblock/'.$siteBlockId.'/transitions/submit_for_review', $hostA, $siteAAdminToken, ['comment' => 'Review']);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$this->jsonRequest('POST', '/api/content/publishing/reusableblock/'.$siteBlockId.'/transitions/approve', $hostA, $siteAAdminToken, ['comment' => 'OK']);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->jsonRequest('POST', '/api/admin/reusable-blocks/'.$siteBlockId.'/publish', $hostA, $siteAAdminToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		self::assertTrue($this->decodeJson()['isPublished'] ?? false);

		$this->jsonRequest('POST', '/api/admin/reusable-blocks/'.$siteBlockId.'/unpublish', $hostA, $siteAAdminToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		self::assertFalse($this->decodeJson()['isPublished'] ?? true);
	}

	public function testLocaleVariantsCascadesAndRouting(): void
	{
		[$siteAId, $hostA] = $this->createSiteWithApp('site-a2');
		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('sec-admin-a2', ['ROLE_ADMIN'], $siteAId);
		$pageA = $this->createPage($siteAId, 'Site A Page', 'site-a-page');
		$this->entityManager->clear();

		// 3. Localized page variant save/publish + invalid contentLocale guard
		$this->jsonRequest('POST', '/api/editor/save', $hostA, $siteAAdminToken, [
			'contextType' => 'object',
			'contextId' => (int) $pageA->getId(),
			'contentLocale' => 'invalid locale!!',
			'tree' => ['main' => [['id' => 'blk_loc', 'type' => 'container', 'children' => []]]],
		]);
		self::assertSame(400, $this->client->getResponse()->getStatusCode());

		$this->jsonRequest('POST', '/api/editor/save', $hostA, $siteAAdminToken, [
			'contextType' => 'object',
			'contextId' => (int) $pageA->getId(),
			'contentLocale' => 'fr-CA',
			'tree' => ['main' => [['id' => 'blk_fr', 'type' => 'container', 'children' => []]]],
		]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->jsonRequest('POST', '/api/content/publishing/page/'.$pageA->getId().'/transitions/submit_for_review', $hostA, $siteAAdminToken, ['comment' => 'Review']);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$this->jsonRequest('POST', '/api/content/publishing/page/'.$pageA->getId().'/transitions/approve', $hostA, $siteAAdminToken, ['comment' => 'Approved']);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());

		$this->jsonRequest('POST', '/api/editor/publish', $hostA, $siteAAdminToken, [
			'contextType' => 'object',
			'contextId' => (int) $pageA->getId(),
			'contentLocale' => 'fr-CA',
		]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->entityManager->clear();
		$tokenStorage = self::getContainer()->get('security.token_storage');
		self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class, $tokenStorage);
		$tokenStorage->setToken(null);
		$reloadedPageA = self::getService(PageRepository::class)->find((int) $pageA->getId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		self::assertNotNull($reloadedPageA);
		self::assertSame('blk_fr', $reloadedPageA->getDynamicBlocksForLocale('fr-CA')['main'][0]['id'] ?? null);

		// 4. Template DELETE 409 / ?force=1 & Page DELETE 409 / ?force=1 reparent
		$templateA = $this->createTemplate($siteAId, 'Template A');
		$templateAId = (int) $templateA->getId();
		$pageWithTpl = $this->createPage($siteAId, 'Templated Page', 'tpl-page-'.bin2hex(random_bytes(3)), $templateAId);

		$this->jsonRequest('DELETE', '/api/admin/templates/'.$templateAId, $hostA, $siteAAdminToken);
		self::assertSame(409, $this->client->getResponse()->getStatusCode());

		$this->jsonRequest('DELETE', '/api/admin/templates/'.$templateAId.'?force=1', $hostA, $siteAAdminToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->entityManager->clear();
		$tokenStorage = self::getContainer()->get('security.token_storage');
		self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class, $tokenStorage);
		$tokenStorage->setToken(null);
		$clearedPage = self::getService(PageRepository::class)->find((int) $pageWithTpl->getId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		self::assertNull($clearedPage?->getProperties()->get('template_id')?->getValue());

		$parentSlug = 'parent-'.bin2hex(random_bytes(3));
		$this->jsonRequest('POST', '/api/admin/pages', $hostA, $siteAAdminToken, [
			'title' => 'Parent',
			'slug' => $parentSlug,
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$parentId = (int) ($this->decodeJson()['id'] ?? 0);
		$this->createdIds[] = $parentId;

		$childSlug = 'child-'.bin2hex(random_bytes(3));
		$this->jsonRequest('POST', '/api/admin/pages', $hostA, $siteAAdminToken, [
			'title' => 'Child',
			'slug' => $childSlug,
			'parentId' => $parentId,
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$childId = (int) ($this->decodeJson()['id'] ?? 0);
		$this->createdIds[] = $childId;

		$em = $this->em();
		$parentEntity = $em->find(Page::class, $parentId);
		$childEntity = $em->find(Page::class, $childId);
		self::assertInstanceOf(Page::class, $parentEntity);
		self::assertInstanceOf(Page::class, $childEntity);
		$parentEntity->setIsPublished(true);
		$childEntity->setIsPublished(true);
		$em->flush();

		// 5. PublicContentRouteResolver legacy slug fallback must NOT match nested child at root
		self::getService(PublishedContentContext::class)->setLive();
		$resolver = self::getService(PublicContentRouteResolver::class);
		$siteAEntity = $em->find(Site::class, $siteAId);
		self::assertNotNull($siteAEntity);
		SiteRegistry::pushSite($siteAEntity);
		try {
			self::assertNull($resolver->resolve($childSlug));
			self::assertNotNull($resolver->resolve($parentSlug.'/'.$childSlug));
		} finally {
			SiteRegistry::popSite();
		}

		// Page DELETE 409 when it has children, 200 with ?force=1 reparenting child to root
		$this->jsonRequest('DELETE', '/api/admin/pages/'.$parentId, $hostA, $siteAAdminToken);
		self::assertSame(409, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->jsonRequest('DELETE', '/api/admin/pages/'.$parentId.'?force=1', $hostA, $siteAAdminToken);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		$this->em()->clear();
		$reparentedChild = self::getService(PageRepository::class)->find($childId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		self::assertNotNull($reparentedChild);
		self::assertNull($reparentedChild->getParentId());
		self::assertSame($childSlug, $reparentedChild->getPagePath());
	}

	public function testContentTypeSearchableValidationAndCrossSiteSlug(): void
	{
		[$siteAId, $hostA] = $this->createSiteWithApp('site-ct-a');
		[$siteBId, $hostB] = $this->createSiteWithApp('site-ct-b');
		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('sec-ct-admin-a', ['ROLE_ADMIN'], $siteAId);
		$this->entityManager->clear();

		$typeSlug = 'art_'.bin2hex(random_bytes(3));
		$this->jsonRequest('POST', '/api/admin/content-types', $hostA, $siteAAdminToken, [
			'label' => 'Article '.bin2hex(random_bytes(2)),
			'slug' => $typeSlug,
			'routePrefix' => '',
			'fields' => [
				['name' => 'body', 'label' => 'Body', 'type' => 'richtext', 'required' => true, 'localized' => true],
			],
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$this->createdIds[] = (int) $this->decodeJson()['id'];

		// 6. C2: ContentType rejects searchable on non-localized field, and allows identical slug on Site B
		$tokenStorage = self::getContainer()->get('security.token_storage');
		self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class, $tokenStorage);
		$tokenStorage->setToken(null);
		[$siteBAdmin, $siteBAdminToken] = $this->createUserWithToken('sec-admin-b', ['ROLE_ADMIN'], $siteBId);
		$this->jsonRequest('POST', '/api/admin/content-types', $hostA, $siteAAdminToken, [
			'label' => 'Invalid Searchable',
			'slug' => 'inv_'.bin2hex(random_bytes(3)),
			'fields' => [
				['name' => 'note', 'label' => 'Note', 'type' => 'text', 'localized' => false, 'searchable' => true],
			],
		]);
		self::assertSame(400, $this->client->getResponse()->getStatusCode());

		$this->jsonRequest('POST', '/api/admin/content-types', $hostB, $siteBAdminToken, [
			'label' => 'Article Site B',
			'slug' => $typeSlug,
			'fields' => [
				['name' => 'body', 'label' => 'Body', 'type' => 'text', 'localized' => true],
			],
		]);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$this->createdIds[] = (int) ($this->decodeJson()['id'] ?? 0);
	}

	private function em(): EntityManagerInterface
	{
		return self::getService(EntityManagerInterface::class);
	}

	/** @param array<string, mixed>|null $body */
	private function jsonRequest(string $method, string $uri, string $host, string $token, ?array $body = null): void
	{
		$tokenStorage = self::getContainer()->get('security.token_storage');
		self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class, $tokenStorage);
		$tokenStorage->setToken(null);
		self::getService(PublishedContentContext::class)->reset();
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
		$this->client->request(
			$method,
			$uri,
			[],
			[],
			[
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $token,
				'CONTENT_TYPE' => 'application/json',
			],
			null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR),
		);
	}

	/** @return array<string, mixed> */
	private function decodeJson(): array
	{
		$decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}

	/** @return array{0: int, 1: string} */
	private function createSiteWithApp(string $prefix): array
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', $prefix.'-app-'.bin2hex(random_bytes(2)));
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$host = $prefix.'-'.bin2hex(random_bytes(4)).'.example.test';
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $host);
		$site->setProperty('application', $app->getId());
		$this->entityManager->persist($site);
		$this->entityManager->flush();
		$siteId = (int) $site->getId();
		$this->createdIds[] = $siteId;
		$this->createdSiteIds[] = $siteId;

		$partitions = new SitePartitionManager($this->connection, $this->tables);
		$partitions->ensurePartition('objects', $siteId, $now);
		$partitions->ensurePartition('content_revisions', $siteId, $now);

		return [$siteId, $host];
	}

	/**
	 * @param list<string> $roles
	 *
	 * @return array{0: User, 1: string}
	 */
	private function createUserWithToken(string $prefix, array $roles, int $siteId): array
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', $prefix.'-'.bin2hex(random_bytes(4)));
		$user->setProperty('email', $prefix.'-'.bin2hex(random_bytes(4)).'@example.test');
		$user->setProperty('password', password_hash('Secret123!', PASSWORD_BCRYPT, ['cost' => 4]));
		$user->setProperty('roles', [$siteId => $roles]);
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		$raw = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setToken($raw);
		$token->setSiteId(0);
		$token->setCreatorId((int) $user->getId());
		$token->setCreatedDate($now);
		$token->setUser($user);
		$token->setExpiresAt($now->modify('+1 hour'));
		$token->setAuthenticationProofs(['password' => time()]);
		$this->entityManager->persist($token);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $token->getId();

		return [$user, $raw];
	}

	private function createPage(int $siteId, string $title, string $slug, ?int $templateId = null, ?int $parentId = null): Page
	{
		$page = new Page();
		$page->setSiteId($siteId);
		$page->setCreatorId(0);
		$page->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', $title);
		$page->setProperty('slug', $slug);
		if (null !== $templateId) {
			$page->setProperty('template_id', $templateId);
		}
		if (null !== $parentId) {
			$page->setParentId($parentId);
		}
		$this->entityManager->persist($page);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $page->getId();

		return $page;
	}

	private function createTemplate(int $siteId, string $title): Template
	{
		$template = new Template();
		$template->setSiteId($siteId);
		$template->setCreatorId(0);
		$template->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$template->setProperties(new ArrayCollection());
		$template->setProperty('title', $title);
		$template->setProperty('layout', Template::DEFAULT_LAYOUT);
		$template->setProperty('rules', []);
		$template->setProperty('dynamic_blocks', []);
		$this->entityManager->persist($template);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $template->getId();

		return $template;
	}

	private function createGlobalReusableBlock(): ReusableBlock
	{
		$block = new ReusableBlock();
		$block->setSiteId(0);
		$block->setCreatorId(0);
		$block->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$block->setProperties(new ArrayCollection());
		$block->setKind(ReusableBlock::KIND_SYNCED);
		$block->setTitle('Global Block '.bin2hex(random_bytes(2)));
		$block->setSlug('global-block-'.bin2hex(random_bytes(3)));
		$block->setBlocksDraft(['main' => [['id' => 'blk_g', 'type' => 'heading', 'content' => ['text' => 'Global']]]]);
		$block->setBlocks(['main' => [['id' => 'blk_g', 'type' => 'heading', 'content' => ['text' => 'Global']]]]);
		$block->setIsPublished(true);
		$this->entityManager->persist($block);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $block->getId();

		return $block;
	}
}
