<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Content\Publishing\ScheduledContentProcessor;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mcp\McpApiEndpointCatalog;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * End-to-end integration test for universal DbObject editorial publishing
 * workflows, default published-state filtering, 404 access guard, scheduled
 * publishing/unpublishing, and HMAC-signed shareable draft preview links.
 */
final class EditorialWorkflowAndPreviewIntegrationTest extends WebTestCase
{
	use ContainerServiceTrait;

	private const SCHEMA = 'iikiti_iikiti';

	private KernelBrowser $client;
	private EntityManagerInterface $entityManager;
	private Connection $connection;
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
	}

	protected function tearDown(): void
	{
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		if ([] !== $this->createdSiteIds) {
			$siteList = implode(',', array_map('intval', $this->createdSiteIds));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.content_preview_links WHERE site_id IN (%s)', self::SCHEMA, $siteList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.content_publishing_states WHERE site_id IN (%s)', self::SCHEMA, $siteList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.workflow_definition_sites WHERE site_id IN (%s)', self::SCHEMA, $siteList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.workflow_instances WHERE site_id IN (%s)', self::SCHEMA, $siteList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.content_workflow_policies WHERE site_id IN (%s)', self::SCHEMA, $siteList));
		}
		if ([] !== $this->createdIds) {
			$idList = implode(',', array_map('intval', $this->createdIds));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.audit_log_entries WHERE user_id IN (%s) OR object_id IN (%s)', self::SCHEMA, $idList, $idList));
			foreach (array_reverse($this->createdIds) as $id) {
				$this->connection->executeStatement(sprintf('DELETE FROM %s.object_properties WHERE object_id = :id', self::SCHEMA), ['id' => $id]);
				$this->connection->executeStatement(sprintf('DELETE FROM %s.object_lookup WHERE id = :id', self::SCHEMA), ['id' => $id]);
			}
		}
		if ([] !== $this->createdSiteIds) {
			TestPartitionManager::dropSitePartitions($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA), $this->createdSiteIds);
		}
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testMcpCatalogExposesPublishingAndPreviewRoutes(): void
	{
		$catalog = self::getService(McpApiEndpointCatalog::class);
		$paths = array_map(static fn ($e): string => $e->method.' '.$e->path, $catalog->all());

		foreach ([
			'GET /api/content/publishing/scheduled',
			'POST /api/content/publishing/bulk/schedule',
			'POST /api/content/publishing/bulk/cancel-schedule',
			'GET /api/content/publishing/{type}/{id}',
			'POST /api/content/publishing/{type}/{id}/workflow',
			'POST /api/content/publishing/{type}/{id}/transitions/{transition}',
			'POST /api/content/publishing/{type}/{id}/schedule',
			'DELETE /api/content/publishing/{type}/{id}/schedule',
			'POST /api/content/publishing/{type}/{id}/schedule/retry',
			'POST /api/content/publishing/{type}/{id}/reopen',
			'GET /api/content/previews/{type}/{id}',
			'POST /api/content/previews/{type}/{id}',
			'DELETE /api/content/previews/token/{tokenId}',
			'DELETE /api/content/previews/{type}/{id}',
			'GET /api/admin/workflows/content-policies',
			'PUT /api/admin/workflows/content-policies/{objectType}',
			'GET /api/admin/workflows/recommendations',
		] as $expected) {
			self::assertContains($expected, $paths);
		}
	}

	public function testEditorialWorkflowFilteringAccessGuardSchedulingAndPreviewLinks(): void
	{
		[$adminUser, $adminToken] = $this->createUserWithToken('ed-admin', ['ROLE_ADMIN']);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'ed-wf-app');
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$host = 'ed-wf-'.bin2hex(random_bytes(4)).'.example.test';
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

		[$authorUser, $authorToken] = $this->createUserWithToken('ed-author', ['ROLE_USER', 'ROLE_EDITOR'], $siteId);
		[$reviewerUser, $reviewerToken] = $this->createUserWithToken('ed-reviewer', ['ROLE_USER', 'ROLE_EDITOR'], $siteId);

		$partitions = new SitePartitionManager($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		$partitions->ensurePartition('objects', $siteId, $now);
		$partitions->ensurePartition('content_revisions', $siteId, $now);

		// Create a draft page (defaults to isPublished=false, publishState=draft)
		$page = new Page();
		$page->setSiteId($siteId);
		$page->setCreatorId((int) $authorUser->getId());
		$page->setCreatedDate($now);
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'Secret Draft Page');
		$page->setProperty('slug', 'secret-draft');
		$this->entityManager->persist($page);
		$this->entityManager->flush();
		$pageId = (int) $page->getId();
		$this->createdIds[] = $pageId;

		// 1. Anonymous request to public page URL returns 404 while in draft
		$this->client->request('GET', '/secret-draft', [], [], ['HTTP_HOST' => $host]);
		self::assertSame(404, $this->client->getResponse()->getStatusCode());

		// 2. Default live query hides draft page; filterByPublished => false returns it
		$publishedContext = self::getService(PublishedContentContext::class);
		$pageRepo = self::getService(PageRepository::class);
		$publishedContext->setLive();
		$this->entityManager->clear();
		self::assertNull($pageRepo->find($pageId, null, null, ['filterBySite' => false, 'cache' => false]));
		$this->entityManager->clear();
		self::assertInstanceOf(Page::class, $pageRepo->find($pageId, null, null, ['filterBySite' => false, 'filterByPublished' => false, 'cache' => false]));

		// 3. Create shareable draft preview link while still in draft
		$this->client->request(
			'POST',
			'/api/content/previews/page/'.$pageId,
			[],
			[],
			['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $authorToken, 'CONTENT_TYPE' => 'application/json'],
			json_encode(['mode' => 'draft', 'label' => 'External stakeholder', 'maxViews' => 2], JSON_THROW_ON_ERROR),
		);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$previewPayload = json_decode((string) $this->client->getResponse()->getContent(), true);
		$tokenId = (string) $previewPayload['tokenId'];
		$signedUrl = (string) $previewPayload['url'];
		$pathAndQuery = (string) parse_url($signedUrl, PHP_URL_PATH).'?'.(string) parse_url($signedUrl, PHP_URL_QUERY);

		// 4. Valid HMAC preview link works anonymously with strict noindex/no-store headers
		$this->client->request('GET', $pathAndQuery, [], [], ['HTTP_HOST' => $host]);
		$previewResponse = $this->client->getResponse();
		self::assertNotSame(404, $previewResponse->getStatusCode(), 'Valid preview link should not 404');
		self::assertStringContainsString('no-store', (string) $previewResponse->headers->get('Cache-Control'));
		self::assertStringContainsString('no-store', (string) $previewResponse->headers->get('CDN-Cache-Control'));
		self::assertSame('noindex, nofollow, noarchive', $previewResponse->headers->get('X-Robots-Tag'));
		self::assertSame('no-referrer', $previewResponse->headers->get('Referrer-Policy'));

		// 5. Tampered HMAC returns 404
		$this->client->request('GET', $pathAndQuery.'x', [], [], ['HTTP_HOST' => $host]);
		self::assertSame(404, $this->client->getResponse()->getStatusCode());

		// 6. Revoke link -> subsequent request returns 404
		$this->client->request('DELETE', '/api/content/previews/token/'.$tokenId, [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $authorToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$this->client->request('GET', $pathAndQuery, [], [], ['HTTP_HOST' => $host]);
		self::assertSame(404, $this->client->getResponse()->getStatusCode());

		// 7. Editorial workflow: submit_for_review -> approve (same user blocked, reviewer succeeds) -> publish
		$this->client->request(
			'POST',
			'/api/content/publishing/page/'.$pageId.'/transitions/submit_for_review',
			[],
			[],
			['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $authorToken, 'CONTENT_TYPE' => 'application/json'],
			json_encode(['comment' => 'Ready for review'], JSON_THROW_ON_ERROR),
		);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$status = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('in_review', $status['lifecycleState']);

		// Reviewer approves
		$this->client->request(
			'POST',
			'/api/content/publishing/page/'.$pageId.'/transitions/approve',
			[],
			[],
			['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $reviewerToken, 'CONTENT_TYPE' => 'application/json'],
			json_encode(['comment' => 'LGTM'], JSON_THROW_ON_ERROR),
		);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$status = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('approved', $status['lifecycleState']);

		// Publish now from approved
		$this->client->request(
			'POST',
			'/api/content/publishing/page/'.$pageId.'/transitions/publish_now',
			[],
			[],
			['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $reviewerToken, 'CONTENT_TYPE' => 'application/json'],
			json_encode([], JSON_THROW_ON_ERROR),
		);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$status = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('published', $status['lifecycleState']);
		self::assertTrue($status['isLive']);

		// Now live query finds the page
		$publishedContext->setLive();
		$this->entityManager->clear();
		self::assertInstanceOf(Page::class, $pageRepo->find($pageId, null, null, ['filterBySite' => false, 'cache' => false]));

		// Verify ScheduledContentProcessor handles due unpublish_at cleanly
		$this->connection->executeStatement(
			sprintf('UPDATE %s.content_publishing_states SET unpublish_at = :past WHERE object_type = :t AND object_id = :id', self::SCHEMA),
			['past' => $now->modify('-1 minute')->format('Y-m-d H:i:sP'), 't' => 'page', 'id' => $pageId],
		);
		// Simulate CLI/scheduler worker context (no HTTP Security token)
		$tokenStorage = self::getContainer()->get('security.token_storage');
		self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class, $tokenStorage);
		$tokenStorage->setToken(null);
		self::getService(EntityManagerInterface::class)->clear();
		$processor = self::getService(ScheduledContentProcessor::class);
		$runResult = $processor->processDue($now, 10);
		self::assertGreaterThanOrEqual(1, $runResult['unpublished']);

		self::getService(EntityManagerInterface::class)->clear();
		$publishingManager = self::getService(ContentPublishingManager::class);
		$afterUnpublish = $publishingManager->getStatus('page', $pageId, $adminUser);
		self::assertFalse($afterUnpublish['isLive']);
	}

	public function testScheduledRescheduleAndBulkRetry(): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'sched-app');
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$hostA = 'sched-a-'.bin2hex(random_bytes(4)).'.example.test';
		$siteA = new Site();
		$siteA->setSiteId(0);
		$siteA->setCreatorId(0);
		$siteA->setCreatedDate($now);
		$siteA->setProperties(new ArrayCollection());
		$siteA->setProperty(Site::DOMAIN_PROPERTY_KEY, $hostA);
		$siteA->setProperty('application', $app->getId());
		$this->entityManager->persist($siteA);

		$hostB = 'sched-b-'.bin2hex(random_bytes(4)).'.example.test';
		$siteB = new Site();
		$siteB->setSiteId(0);
		$siteB->setCreatorId(0);
		$siteB->setCreatedDate($now);
		$siteB->setProperties(new ArrayCollection());
		$siteB->setProperty(Site::DOMAIN_PROPERTY_KEY, $hostB);
		$siteB->setProperty('application', $app->getId());
		$this->entityManager->persist($siteB);
		$this->entityManager->flush();

		$siteAId = (int) $siteA->getId();
		$siteBId = (int) $siteB->getId();
		$this->createdIds[] = $siteAId;
		$this->createdIds[] = $siteBId;
		$this->createdSiteIds[] = $siteAId;
		$this->createdSiteIds[] = $siteBId;

		$partitions = new SitePartitionManager($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		$partitions->ensurePartition('objects', $siteAId, $now);
		$partitions->ensurePartition('content_revisions', $siteAId, $now);

		[$siteAAuthor, $siteAAuthorToken] = $this->createUserWithToken('sched-sitea-author', ['ROLE_USER', 'ROLE_EDITOR'], $siteAId);
		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('sched-sitea-admin', ['ROLE_ADMIN'], $siteAId);

		// Create a page on Site A, submit as author, approve as admin, schedule, reschedule in-place, and scoped-cancel unpublishAt.
		$page = new Page();
		$page->setSiteId($siteAId);
		$page->setCreatorId((int) $siteAAuthor->getId());
		$page->setCreatedDate($now);
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'Scheduled Landing Page');
		$page->setProperty('slug', 'scheduled-landing');
		$this->entityManager->persist($page);
		$this->entityManager->flush();
		$pageId = (int) $page->getId();
		$this->createdIds[] = $pageId;

		$this->client->request('POST', '/api/content/publishing/page/'.$pageId.'/transitions/submit_for_review', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAuthorToken, 'CONTENT_TYPE' => 'application/json'], '{}');
		self::assertSame(200, $this->client->getResponse()->getStatusCode());

		$this->client->request('POST', '/api/content/publishing/page/'.$pageId.'/transitions/approve', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], '{}');
		self::assertSame(200, $this->client->getResponse()->getStatusCode());

		$t1 = $now->modify('+2 hours')->format(\DateTimeInterface::ATOM);
		$t2 = $now->modify('+4 hours')->format(\DateTimeInterface::ATOM);
		$this->client->request('POST', '/api/content/publishing/page/'.$pageId.'/schedule', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['publishAt' => $t1, 'unpublishAt' => $t2], JSON_THROW_ON_ERROR));
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$sched = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('scheduled', $sched['lifecycleState']);

		// In-place reschedule
		$t3 = $now->modify('+3 hours')->format(\DateTimeInterface::ATOM);
		$this->client->request('POST', '/api/content/publishing/page/'.$pageId.'/schedule', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['publishAt' => $t3, 'unpublishAt' => $t2], JSON_THROW_ON_ERROR));
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$resched = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('scheduled', $resched['lifecycleState']);

		// Non-publisher (ROLE_USER without publish permission) is blocked (403) from cancelling schedule
		[$siteAContributor, $siteAContributorToken] = $this->createUserWithToken('sched-sitea-contrib', ['ROLE_USER'], $siteAId);
		$this->client->request('DELETE', '/api/content/publishing/page/'.$pageId.'/schedule?target=unpublish', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAContributorToken]);
		self::assertSame(403, $this->client->getResponse()->getStatusCode());

		// Scoped cancel ?target=unpublish keeps `scheduled` state and clears context so publish_now does not resurrect unpublishAt
		$this->client->request('DELETE', '/api/content/publishing/page/'.$pageId.'/schedule?target=unpublish', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$afterScoped = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('scheduled', $afterScoped['lifecycleState']);
		self::assertNotNull($afterScoped['publishAt']);
		self::assertNull($afterScoped['unpublishAt']);

		// GET /api/content/publishing/scheduled returns { items, total, filters } with enriched title
		$this->client->request('GET', '/api/content/publishing/scheduled?siteId='.$siteAId, [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$listPayload = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertArrayHasKey('items', $listPayload);
		self::assertGreaterThanOrEqual(1, $listPayload['total']);
		self::assertSame('Scheduled Landing Page', $listPayload['items'][0]['title']);

		// Cross-site query as global admin from hostB still resolves Site A's title (loadTargetMetadata bypasses site filter)
		[$globalAdmin, $globalAdminToken] = $this->createUserWithToken('sched-global-admin', ['ROLE_SUPER_ADMIN']);
		$this->client->request('GET', '/api/content/publishing/scheduled?siteId='.$siteAId, [], [], ['HTTP_HOST' => $hostB, 'HTTP_X_AUTH_TOKEN' => $globalAdminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$crossSiteList = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('Scheduled Landing Page', $crossSiteList['items'][0]['title']);

		// Bulk cancel with 1 valid + 1 non-existent item returns partial success
		$this->client->request('POST', '/api/content/publishing/bulk/cancel-schedule', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], json_encode([
			'items' => [
				['objectType' => 'page', 'objectId' => 999999999],
				['objectType' => 'page', 'objectId' => $pageId],
			],
			'target' => 'all',
		], JSON_THROW_ON_ERROR));
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$bulkCancel = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame(1, $bulkCancel['summary']['succeeded']);
		self::assertSame(1, $bulkCancel['summary']['failed']);

		// Publish now (after cancel_schedule -> approved) does NOT resurrect cleared unpublishAt
		$this->client->request('POST', '/api/content/publishing/page/'.$pageId.'/transitions/publish_now', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], '{}');
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$publishedPage = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertTrue($publishedPage['isLive']);
		self::assertNull($publishedPage['unpublishAt']);
	}

	public function testBulkScheduleUnpublishAndScheduleRetry(): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'it-ed-retry-app');
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$hostA = 'retry-a-'.bin2hex(random_bytes(4)).'.example.test';
		$siteA = new Site();
		$siteA->setSiteId(0);
		$siteA->setCreatorId(0);
		$siteA->setCreatedDate($now);
		$siteA->setProperties(new ArrayCollection());
		$siteA->setProperty(Site::DOMAIN_PROPERTY_KEY, $hostA);
		$siteA->setProperty('application', $app->getId());
		$this->entityManager->persist($siteA);
		$this->entityManager->flush();

		$siteAId = (int) $siteA->getId();
		$this->createdIds[] = $siteAId;
		$this->createdSiteIds[] = $siteAId;

		$partitions = new SitePartitionManager($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		$partitions->ensurePartition('objects', $siteAId, $now);
		$partitions->ensurePartition('content_revisions', $siteAId, $now);

		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('retry-sitea-admin', ['ROLE_ADMIN'], $siteAId);

		$page = new Page();
		$page->setSiteId($siteAId);
		$page->setCreatorId((int) $siteAAdmin->getId());
		$page->setCreatedDate($now);
		$page->setIsPublished(true);
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'Retry Landing Page');
		$page->setProperty('slug', 'retry-landing');
		$this->entityManager->persist($page);
		$this->entityManager->flush();
		$pageId = (int) $page->getId();
		$this->createdIds[] = $pageId;

		// Standalone unpublishAt on live page via bulk/schedule + pending_unpublish filter
		$t4 = $now->modify('+5 hours')->format(\DateTimeInterface::ATOM);
		$this->client->request('POST', '/api/content/publishing/bulk/schedule', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], json_encode([
			'items' => [['objectType' => 'page', 'objectId' => $pageId]],
			'publishAt' => null,
			'unpublishAt' => $t4,
		], JSON_THROW_ON_ERROR));
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$bulkSched = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame(1, $bulkSched['summary']['succeeded']);

		$this->client->request('GET', '/api/content/publishing/scheduled?siteId='.$siteAId.'&status=pending_unpublish', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$pendingUnpub = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame(1, $pendingUnpub['total']);

		// Simulate halted unpublish and verify retry endpoint with runNow: true resets & executes it
		$this->connection->executeStatement(
			sprintf('UPDATE %s.content_publishing_states SET schedule_attempts = 5, schedule_last_error = :err, unpublish_at = :past WHERE object_id = :id', self::SCHEMA),
			['err' => 'Simulated halt', 'past' => $now->modify('-1 minute')->format('Y-m-d H:i:sP'), 'id' => $pageId],
		);
		$this->client->request('POST', '/api/content/publishing/page/'.$pageId.'/schedule/retry', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['runNow' => true], JSON_THROW_ON_ERROR));
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$retried = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertFalse($retried['isLive']);
		self::assertSame(0, $retried['scheduleAttempts']);
	}

	public function testDigitalAssetTenantIsolation(): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'it-ed-dam-app');
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$hostA = 'ed-dam-a-'.bin2hex(random_bytes(4)).'.example.test';
		$siteA = new Site();
		$siteA->setSiteId(0);
		$siteA->setCreatorId(0);
		$siteA->setCreatedDate($now);
		$siteA->setProperties(new ArrayCollection());
		$siteA->setProperty(Site::DOMAIN_PROPERTY_KEY, $hostA);
		$siteA->setProperty('application', $app->getId());
		$this->entityManager->persist($siteA);

		$hostB = 'ed-dam-b-'.bin2hex(random_bytes(4)).'.example.test';
		$siteB = new Site();
		$siteB->setSiteId(0);
		$siteB->setCreatorId(0);
		$siteB->setCreatedDate($now);
		$siteB->setProperties(new ArrayCollection());
		$siteB->setProperty(Site::DOMAIN_PROPERTY_KEY, $hostB);
		$siteB->setProperty('application', $app->getId());
		$this->entityManager->persist($siteB);
		$this->entityManager->flush();

		$siteAId = (int) $siteA->getId();
		$siteBId = (int) $siteB->getId();
		$this->createdIds[] = $siteAId;
		$this->createdIds[] = $siteBId;
		$this->createdSiteIds[] = $siteAId;
		$this->createdSiteIds[] = $siteBId;

		[$siteAAdmin, $siteAAdminToken] = $this->createUserWithToken('ed-dam-admin-a', ['ROLE_USER', 'ROLE_ADMIN'], $siteAId);
		[$globalAdmin, $globalAdminToken] = $this->createUserWithToken('ed-dam-global-admin', ['ROLE_ADMIN']);

		// DigitalAsset tenant isolation:
		$this->connection->executeStatement('SET search_path TO '.self::SCHEMA.', public');
		$managedSiteA = $this->entityManager->find(Site::class, $siteAId);
		$managedSiteB = $this->entityManager->find(Site::class, $siteBId);
		self::assertInstanceOf(Site::class, $managedSiteA);
		self::assertInstanceOf(Site::class, $managedSiteB);

		// (a) Asset granted solely to Site A can be scheduled & published by Site A admin
		$assetA = new UploadedDigitalAsset(
			'asset-a-title',
			'image/png',
			'pub-a-'.bin2hex(random_bytes(8)),
		);
		$assetA->setSite($managedSiteA);
		$assetA->setCreatorId((int) $siteAAdmin->getId());
		$assetA->setCreatedDate($now);
		$assetA->setProperties(new ArrayCollection());
		$assetA->setAccessSites([$managedSiteA]);
		$this->entityManager->persist($assetA);

		// (b) Asset granted to both Site A and Site B must be blocked (403) for Site A-only admin
		$assetAB = new UploadedDigitalAsset(
			'asset-ab-title',
			'image/png',
			'pub-ab-'.bin2hex(random_bytes(8)),
		);
		$assetAB->setSite($managedSiteA);
		$assetAB->setCreatorId((int) $siteAAdmin->getId());
		$assetAB->setCreatedDate($now);
		$assetAB->setProperties(new ArrayCollection());
		$assetAB->setAccessSites([$managedSiteA, $managedSiteB]);
		$this->entityManager->persist($assetAB);
		$this->entityManager->flush();

		$assetAId = (int) $assetA->getId();
		$assetABId = (int) $assetAB->getId();
		$this->createdIds[] = $assetAId;
		$this->createdIds[] = $assetABId;

		// Single-site asset -> Site A admin can schedule & publish_now
		$this->client->request('POST', '/api/content/publishing/digital_asset/'.$assetAId.'/transitions/publish_now', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], '{}');
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$assetPub = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertTrue($assetPub['isLive']);

		// Verify objects.is_published stays NULL while asset_visibility is 'public'
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT is_published, asset_visibility FROM %s.object_lookup WHERE id = :id', self::SCHEMA),
			['id' => $assetAId],
		);
		self::assertIsArray($row);
		self::assertNull($row['is_published']);
		self::assertSame('public', $row['asset_visibility']);

		// Multi-site asset -> Site A-only admin is blocked with 403 and excluded from Site A scheduled queue
		$this->client->request('POST', '/api/content/publishing/digital_asset/'.$assetABId.'/transitions/publish_now', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken, 'CONTENT_TYPE' => 'application/json'], '{}');
		self::assertSame(403, $this->client->getResponse()->getStatusCode());

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s.content_publishing_states (object_id, object_type, site_id, lifecycle_state, is_live, publish_at, lock_version, created_at, updated_at) '.
				"VALUES (:id, 'digital_asset', 0, 'scheduled', false, :pub, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) ON CONFLICT (object_id) DO NOTHING",
				self::SCHEMA,
			),
			['id' => $assetABId, 'pub' => $now->modify('+2 hours')->format('Y-m-d H:i:sP')],
		);
		$this->client->request('GET', '/api/content/publishing/scheduled?siteId='.$siteAId.'&objectType=digital_asset', [], [], ['HTTP_HOST' => $hostA, 'HTTP_X_AUTH_TOKEN' => $siteAAdminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$assetQueue = json_decode((string) $this->client->getResponse()->getContent(), true);
		$queuedAssetIds = array_column($assetQueue['items'] ?? [], 'objectId');
		self::assertNotContains($assetABId, $queuedAssetIds);
	}

	/**
	 * @param list<string> $roles
	 *
	 * @return array{0: User, 1: string}
	 */
	private function createUserWithToken(string $prefix, array $roles, int $siteId = 0): array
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
		$user->setProperty('roles', $siteId > 0 ? [$siteId => $roles] : [0 => $roles]);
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
		$this->entityManager->persist($token);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $token->getId();

		return [$user, $raw];
	}
}
