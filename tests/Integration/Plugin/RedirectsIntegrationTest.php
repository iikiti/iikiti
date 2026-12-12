<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Plugin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use iikiti\CMS\Web\Page\PagePathManager;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Service\NotFoundMonitorService;
use iikiti\Extension\Redirects\Service\RedirectManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RedirectsIntegrationTest extends WebTestCase
{
	private KernelBrowser $client;
	private EntityManagerInterface $em;
	private Connection $conn;
	private DatabaseTableNameResolver $tableNames;

	/** @var list<int> */
	private array $createdObjectIds = [];

	/** @var list<int> */
	private array $createdSiteIds = [];

	#[\Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = self::createClient();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = self::getContainer()->get(DatabaseTableNameResolver::class);
		$this->em = $em;
		$this->conn = $em->getConnection();
		$this->tableNames = $tableNames;
	}

	#[\Override]
	protected function tearDown(): void
	{
		foreach ($this->createdSiteIds as $siteId) {
			$this->conn->executeStatement($this->tableNames->qualifySql('DELETE FROM redirect_not_found_logs WHERE site_id = :sid'), ['sid' => $siteId]);
			$this->conn->executeStatement($this->tableNames->qualifySql('DELETE FROM redirect_rules WHERE site_id = :sid'), ['sid' => $siteId]);
			$this->conn->executeStatement($this->tableNames->qualifySql('DELETE FROM page_route_paths WHERE site_id = :sid'), ['sid' => $siteId]);
		}
		foreach (array_reverse($this->createdObjectIds) as $id) {
			$this->conn->executeStatement($this->tableNames->qualifySql('DELETE FROM audit_log_entries WHERE user_id = :id'), ['id' => $id]);
			$this->conn->executeStatement($this->tableNames->qualifySql('DELETE FROM object_properties WHERE object_id = :id'), ['id' => $id]);
			$this->conn->executeStatement($this->tableNames->qualifySql('DELETE FROM object_lookup WHERE id = :id'), ['id' => $id]);
		}
		if ([] !== $this->createdSiteIds) {
			TestPartitionManager::dropSitePartitions($this->conn, $this->tableNames, $this->createdSiteIds);
		}
		parent::tearDown();
	}

	public function testRedirectsRbacAndControllerDispatch(): void
	{
		[$site, $host] = $this->createSite();
		$siteId = (int) $site->getId();
		[$editor, $editorToken] = $this->createUserWithToken($siteId, 'redir-ed', ['ROLE_USER', 'ROLE_EDITOR']);
		[$manager, $managerToken] = $this->createUserWithToken($siteId, 'redir-mgr', ['ROLE_USER', 'ROLE_SITE_MANAGER']);

		// 1. RBAC: ROLE_EDITOR cannot access /controller-targets; ROLE_SITE_MANAGER can
		$this->client->request('GET', '/api/admin/plugins/iikiti-redirects/controller-targets', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $editorToken,
		]);
		self::assertSame(403, $this->client->getResponse()->getStatusCode());

		$this->client->request('GET', '/api/admin/plugins/iikiti-redirects/controller-targets', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $managerToken,
		]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode());
		$targetsPayload = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertIsArray($targetsPayload);
		self::assertNotEmpty($targetsPayload['items'] ?? []);

		// 2. Create 301 redirect via API (ROLE_EDITOR allowed for exact)
		$this->client->request(
			'POST',
			'/api/admin/plugins/iikiti-redirects/rules',
			[],
			[],
			['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $editorToken, 'CONTENT_TYPE' => 'application/json'],
			json_encode(['matchType' => 'exact', 'sourcePattern' => '/promo-old', 'targetUrl' => '/promo-new', 'statusCode' => 301], JSON_THROW_ON_ERROR),
		);
		self::assertSame(201, $this->client->getResponse()->getStatusCode());

		// Runtime 301 redirect + unauthenticated ?edit must NOT bypass
		$this->client->request('GET', '/promo-old?edit=1', [], [], ['HTTP_HOST' => $host]);
		self::assertSame(301, $this->client->getResponse()->getStatusCode());
		self::assertSame('/promo-new?edit=1', $this->client->getResponse()->headers->get('Location'));

		// 3. Create controller-target rule (ROLE_SITE_MANAGER) pointing to `public_robots`
		$this->client->request(
			'POST',
			'/api/admin/plugins/iikiti-redirects/rules',
			[],
			[],
			['HTTP_HOST' => $host, 'HTTP_X_AUTH_TOKEN' => $managerToken, 'CONTENT_TYPE' => 'application/json'],
			json_encode(['actionType' => 'controller', 'matchType' => 'exact', 'sourcePattern' => '/custom-robots', 'targetRoute' => 'public_robots'], JSON_THROW_ON_ERROR),
		);
		self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

		// Live internal dispatch without 3xx redirect
		$this->client->request('GET', '/custom-robots', [], [], ['HTTP_HOST' => $host]);
		self::assertSame(200, $this->client->getResponse()->getStatusCode(), substr((string) $this->client->getResponse()->getContent(), 0, 1200));
		self::assertStringContainsString('User-agent:', (string) $this->client->getResponse()->getContent());
	}

	public function testRedirectsAuto301CsvImportAnd404Monitor(): void
	{
		[$site] = $this->createSite();
		$siteId = (int) $site->getId();
		[$editor] = $this->createUserWithToken($siteId, 'redir-ed2', ['ROLE_USER', 'ROLE_EDITOR']);
		[$manager] = $this->createUserWithToken($siteId, 'redir-mgr2', ['ROLE_USER', 'ROLE_SITE_MANAGER']);

		// 4. Page move -> auto-301 + chain flattening (A -> B -> C flattens A -> C)
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$page = new Page();
		$page->setSiteId($siteId);
		$page->setCreatorId((int) $manager->getId());
		$page->setCreatedDate($now);
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'Moveable');
		$page->setProperty('slug', 'page-a');
		$this->em->persist($page);
		$this->em->flush();
		$this->createdObjectIds[] = (int) $page->getId();

		/** @var PagePathManager $pathManager */
		$pathManager = self::getContainer()->get(PagePathManager::class);
		$pathManager->syncPageAndDescendants($page);

		$page->setProperty('slug', 'page-b');
		$pathManager->syncPageAndDescendants($page);

		$page->setProperty('slug', 'page-c');
		$pathManager->syncPageAndDescendants($page);

		/** @var RedirectManager $redirectManager */
		$redirectManager = self::getContainer()->get(RedirectManager::class);
		$testA = $redirectManager->testUrl($site, '/page-a');
		self::assertTrue($testA['matched']);
		self::assertSame('/page-c', $testA['location']);

		// 5. CSV import: rejects intra-batch duplicate & cycle cleanly without 500
		$csv = "source_pattern,target_url,status_code\n/dup-a,/dest-1,301\n/dup-a,/dest-2,301\n/loop-1,/loop-2,301\n/loop-2,/loop-1,301\n";
		$report = $redirectManager->importCsv($site, $csv, false, (int) $manager->getId());
		self::assertSame(2, $report['created']);
		self::assertSame(2, $report['skipped']);
		self::assertCount(2, $report['errors']);

		// 6. 404 monitor upsert + resolve
		/** @var NotFoundMonitorService $monitor */
		$monitor = self::getContainer()->get(NotFoundMonitorService::class);
		$monitor->recordHit($siteId, '/missing-link', 'https://ref.example.com/a?secret=1', 'TestAgent');
		$monitor->recordHit($siteId, '/missing-link', null, 'TestAgent');
		$list = $monitor->list($siteId, ['status' => 'open']);
		self::assertSame(1, $list['total']);
		self::assertSame(2, $list['items'][0]->getHitCount());
		self::assertSame('https://ref.example.com/a', $list['items'][0]->getLastReferrer());

		$resolved = $monitor->resolve($site, $list['items'][0], ['targetUrl' => '/fixed-link', 'statusCode' => 301], (int) $editor->getId());
		self::assertSame('resolved', $resolved['log']->getStatus());
		self::assertSame(RedirectRule::ACTION_REDIRECT, $resolved['rule']->getActionType());
	}

	/** @return array{0: Site, 1: string} */
	private function createSite(): array
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$host = 'redirects-'.bin2hex(random_bytes(4)).'.test';

		$app = $this->em->getRepository(Application::class)->findOneBy([], ['id' => 'ASC']);
		if (!$app instanceof Application) {
			$app = new Application();
			$app->setSiteId(0);
			$app->setCreatorId(1);
			$app->setCreatedDate($now);
			$app->setProperties(new ArrayCollection());
			$app->setProperty('name', 'Test App');
			$this->em->persist($app);
			$this->em->flush();
			$this->createdObjectIds[] = (int) $app->getId();
		}

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(1);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty('name', 'Redirects Test Site');
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $host);
		$site->setProperty('application', $app->getId());
		$this->em->persist($site);
		$this->em->flush();

		$siteId = (int) $site->getId();
		$this->createdObjectIds[] = $siteId;
		$this->createdSiteIds[] = $siteId;

		$partitions = new SitePartitionManager($this->conn, $this->tableNames);
		$partitions->ensurePartition('objects', $siteId, $now);
		$partitions->ensurePartition('content_revisions', $siteId, $now);

		return [$site, $host];
	}

	/**
	 * @param list<string> $roles
	 *
	 * @return array{0: User, 1: string}
	 */
	private function createUserWithToken(int $siteId, string $prefix, array $roles): array
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$suffix = bin2hex(random_bytes(4));

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', $prefix.'-'.$suffix);
		$user->setProperty('email', $prefix.'-'.$suffix.'@example.test');
		$user->setProperty('password', password_hash('Secret123!', PASSWORD_BCRYPT, ['cost' => 4]));
		$user->setProperty('roles', [$siteId => $roles]);
		$this->em->persist($user);
		$this->em->flush();
		$this->createdObjectIds[] = (int) $user->getId();

		$raw = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setToken($raw);
		$token->setSiteId(0);
		$token->setCreatorId((int) $user->getId());
		$token->setCreatedDate($now);
		$token->setUser($user);
		$token->setExpiresAt($now->modify('+1 hour'));
		$this->em->persist($token);
		$this->em->flush();
		$this->createdObjectIds[] = (int) $token->getId();

		return [$user, $raw];
	}
}
