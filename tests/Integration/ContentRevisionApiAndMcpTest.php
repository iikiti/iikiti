<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mcp\McpApiEndpointCatalog;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Verifies MCP catalog discovery and HTTP behavior (401/403/404/409/200,
 * global templates, site isolation, preview JSON, restore & search-replace)
 * for `/api/content/*`.
 */
final class ContentRevisionApiAndMcpTest extends WebTestCase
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
		if ([] !== $this->createdIds) {
			$idList = implode(',', array_map('intval', $this->createdIds));
			$this->connection->executeStatement(sprintf('DELETE FROM %s.content_revision_heads WHERE target_id IN (%s)', self::SCHEMA, $idList));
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

	public function testMcpCatalogExposesAllContentRevisionAndSearchReplaceRoutes(): void
	{
		$catalog = self::getService(McpApiEndpointCatalog::class);
		$paths = array_map(static fn ($e): string => $e->method.' '.$e->path, $catalog->all());

		foreach ([
			'GET /api/content/revisions/{type}/{id}',
			'GET /api/content/revisions/{type}/{id}/diff',
			'GET /api/content/revisions/{type}/{id}/{number}',
			'GET /api/content/revisions/{type}/{id}/{number}/preview',
			'POST /api/content/revisions/{type}/{id}/checkpoints',
			'POST /api/content/revisions/{type}/{id}/{number}/restore',
			'POST /api/content/search-replace/preview',
			'POST /api/content/search-replace/apply',
			'GET /api/content/search-replace/{runId}',
		] as $expected) {
			self::assertContains($expected, $paths);
		}
	}

	public function testApiEnforcesAuthzAndSiteScope(): void
	{
		$superAdminToken = $this->createUserWithToken('superadmin', ['ROLE_SUPER_ADMIN']);
		$adminToken = $this->createUserWithToken('admin', ['ROLE_ADMIN']);
		$guestToken = $this->createUserWithToken('guest', ['ROLE_USER']);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'rev-api-app');
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$host = 'rev-api-'.bin2hex(random_bytes(4)).'.example.test';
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
		$this->createdSiteIds[] = $siteId + 999;

		$partitions = new SitePartitionManager($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		$partitions->ensurePartition('objects', $siteId, $now);
		$partitions->ensurePartition('content_revisions', $siteId, $now);

		$template = $this->createTemplate($siteId, 'Initial Hero');
		$globalTpl = $this->createTemplate(0, 'Global Hero');
		$otherSiteTpl = $this->createTemplate($siteId + 999, 'Other Site Hero');
		$id = (int) $template->getId();

		// 401 when unauthenticated
		$this->client->request('GET', '/api/content/revisions/template/'.$id, [], [], ['HTTP_HOST' => $host]);
		self::assertSame(401, $this->client->getResponse()->getStatusCode());

		// 403 for unprivileged user
		$this->client->request('GET', '/api/content/revisions/template/'.$id, [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $guestToken]);
		self::assertSame(403, $this->client->getResponse()->getStatusCode());

		// 404 for cross-site target on active site
		$this->client->request('GET', '/api/content/revisions/template/'.$otherSiteTpl->getId(), [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken]);
		self::assertSame(404, $this->client->getResponse()->getStatusCode());

		// Global template (site_id = 0) requires global admin (ROLE_SUPER_ADMIN) for writes
		$this->client->request('POST', '/api/content/revisions/template/'.$globalTpl->getId().'/checkpoints', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode(['note' => 'global denied'], JSON_THROW_ON_ERROR));
		self::assertSame(403, $this->client->getResponse()->getStatusCode());

		$this->client->request('POST', '/api/content/revisions/template/'.$globalTpl->getId().'/checkpoints', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $superAdminToken, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode(['note' => 'global ok'], JSON_THROW_ON_ERROR));
		self::assertContains($this->client->getResponse()->getStatusCode(), [200, 201]);
	}

	public function testApiFullRevisionLifecycleAndRestore(): void
	{
		$adminToken = $this->createUserWithToken('rev-lc-admin', ['ROLE_ADMIN']);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'it-rev-lc-app');
		$this->entityManager->persist($app);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $app->getId();

		$host = 'rev-lc-'.bin2hex(random_bytes(4)).'.example.test';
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

		$partitions = new SitePartitionManager($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		$partitions->ensurePartition('objects', $siteId, $now);
		$partitions->ensurePartition('content_revisions', $siteId, $now);

		$template = $this->createTemplate($siteId, 'Initial Hero');
		$id = (int) $template->getId();

		// Checkpoint -> List (no blocks JSON) -> Diff -> Preview -> Restore (409 then 200)
		$this->client->request('POST', '/api/content/revisions/template/'.$id.'/checkpoints', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['note' => 'cp-1'], JSON_THROW_ON_ERROR));
		self::assertContains($this->client->getResponse()->getStatusCode(), [200, 201]);

		$this->client->request('GET', '/api/content/revisions/template/'.$id, [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$list = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertNotEmpty($list['items']);
		self::assertArrayNotHasKey('blocks', $list['items'][0]);
		$revNum = (int) $list['items'][0]['revisionNumber'];

		$this->client->request('GET', '/api/content/revisions/template/'.$id.'/'.$revNum.'/preview', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$preview = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertStringContainsString("default-src 'none'", $preview['html']);

		// 409 on stale ifMatch
		$this->client->request('POST', '/api/content/revisions/template/'.$id.'/'.$revNum.'/restore', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['scope' => 'both', 'ifMatch' => ['blocks' => 999]], JSON_THROW_ON_ERROR));
		self::assertSame(409, $this->client->getResponse()->getStatusCode());

		// 200 restore
		$this->client->request('POST', '/api/content/revisions/template/'.$id.'/'.$revNum.'/restore', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['scope' => 'blocks', 'note' => 'restored'], JSON_THROW_ON_ERROR));
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		// Search & Replace preview -> apply -> status
		$this->client->request('POST', '/api/content/search-replace/preview', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['search' => 'Initial Hero', 'targetType' => 'template', 'targetId' => $id], JSON_THROW_ON_ERROR));
		/** @var int $srPreviewCode */
		$srPreviewCode = $this->client->getResponse()->getStatusCode();
		self::assertSame(200, $srPreviewCode, (string) $this->client->getResponse()->getContent());
		$srPreview = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame(1, $srPreview['totalMatches']);

		$this->client->request('POST', '/api/content/search-replace/apply', [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken, 'CONTENT_TYPE' => 'application/json'], json_encode(['previewId' => $srPreview['previewId'], 'selection' => 'all', 'replacement' => 'Updated Hero'], JSON_THROW_ON_ERROR));
		/** @var int $srApplyCode */
		$srApplyCode = $this->client->getResponse()->getStatusCode();
		self::assertSame(200, $srApplyCode);
		$srApply = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame(1, $srApply['updatedTargets']);

		$this->client->request('GET', '/api/content/search-replace/'.$srApply['runId'], [], [], ['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $adminToken]);
		/** @var int $srStatusCode */
		$srStatusCode = $this->client->getResponse()->getStatusCode();
		self::assertSame(200, $srStatusCode);
	}

	/** @param list<string> $roles */
	private function createUserWithToken(string $prefix, array $roles): string
	{
		$now = new \DateTimeImmutable();
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', $prefix.'-'.bin2hex(random_bytes(4)));
		$user->setProperty('roles', [0 => $roles]);
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		$tokenValue = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setToken($tokenValue);
		$token->setSiteId(0);
		$token->setCreatedDate($now);
		$token->setUser($user);
		$token->setExpiresAt($now->modify('+1 hour'));
		$this->entityManager->persist($token);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $token->getId();

		return $tokenValue;
	}

	private function createTemplate(int $siteId, string $text): Template
	{
		$t = new Template();
		$t->setSiteId($siteId);
		$t->setCreatorId(0);
		$t->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$t->setProperties(new ArrayCollection());
		$t->setProperty('title', 'api-tpl-'.bin2hex(random_bytes(3)));
		$t->setProperty('blocks_draft', ['main' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => $text]]]]);
		$this->entityManager->persist($t);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $t->getId();

		return $t;
	}
}
