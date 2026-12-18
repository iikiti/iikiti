<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Controller;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Service\DatabaseCacheManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class SiteBlueprintControllerTest extends WebTestCase
{
	private KernelBrowser $client;
	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tableNames;
	private DatabaseCacheManager $cacheManager;
	private string $siteHost = '';
	/** @var list<int> */
	private array $createdUserIds = [];
	/** @var list<int> */
	private array $createdSiteIds = [];

	protected function setUp(): void
	{
		self::ensureKernelShutdown();
		$this->client = static::createClient();
		$container = static::getContainer();
		$this->entityManager = $container->get(EntityManagerInterface::class);
		$this->connection = $container->get(Connection::class);
		$this->tableNames = $container->get(DatabaseTableNameResolver::class);
		$this->cacheManager = $container->get(DatabaseCacheManager::class);
		$host = $this->connection->fetchOne(
			$this->sql("SELECT p.value #>> '{}' FROM objects o INNER JOIN object_properties p ON p.object_id = o.id WHERE o.type = 'site' AND o.site_id = 0 AND p.name = 'domain' ORDER BY o.id ASC LIMIT 1"),
		);
		if (is_string($host) && '' !== $host) {
			$this->siteHost = $host;
			$this->client->setServerParameter('HTTP_HOST', $host);
			$this->client->setServerParameter('HTTP_X_SITE_HOST', $host);
		}
		$this->client->catchExceptions(true);
	}

	protected function tearDown(): void
	{
		foreach ($this->createdSiteIds as $siteId) {
			$this->cleanupSite($siteId);
		}
		if ([] !== $this->createdUserIds) {
			$this->connection->executeStatement(
				$this->sql('DELETE FROM audit_log_entries WHERE site_id IN (:siteIds) OR object_id IN (:userIds) OR user_id IN (:userIds)'),
				['siteIds' => $this->createdSiteIds ?: [-1], 'userIds' => $this->createdUserIds],
				['siteIds' => ArrayParameterType::INTEGER, 'userIds' => ArrayParameterType::INTEGER],
			);
			$tokenIds = array_map('intval', $this->connection->fetchFirstColumn(
				$this->sql("SELECT id FROM objects WHERE type = 'apitoken' AND creator_id IN (:ids)"),
				['ids' => $this->createdUserIds],
				['ids' => ArrayParameterType::INTEGER],
			));
			if ([] !== $tokenIds) {
				$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id IN (:ids)'), ['ids' => $tokenIds], ['ids' => ArrayParameterType::INTEGER]);
				$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE id IN (:ids)'), ['ids' => $tokenIds], ['ids' => ArrayParameterType::INTEGER]);
			}
			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_properties WHERE object_id IN (:ids)'),
				['ids' => $this->createdUserIds],
				['ids' => ArrayParameterType::INTEGER],
			);
			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_lookup WHERE id IN (:ids)'),
				['ids' => $this->createdUserIds],
				['ids' => ArrayParameterType::INTEGER],
			);
		}
		if ([] !== $this->createdSiteIds) {
			$this->cacheManager->bumpGeneration(Site::class);
		}
		parent::tearDown();
	}

	public function testAnonymousAndPlainAdminAccessRules(): void
	{
		$this->client->request('GET', '/api/admin/site-blueprints');
		self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);

		$admin = $this->createUser(['ROLE_ADMIN']);
		$authHeaders = $this->authenticateBearer($admin);

		$this->client->request('GET', '/api/admin/site-blueprints', server: $authHeaders);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
		$payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertFalse($payload['canCreateSite']);
		self::assertCount(5, $payload['blueprints']);

		$this->client->request('GET', '/api/admin/site-blueprints/blog', server: $authHeaders);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$detail = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayHasKey('outline', $detail);
		self::assertArrayHasKey('recordCounts', $detail);

		$this->client->request(
			'POST',
			'/api/admin/site-blueprints/blog/create-site',
			server: array_merge($authHeaders, ['CONTENT_TYPE' => 'application/json']),
			content: json_encode(['name' => 'No Perm', 'domain' => 'noperm.example.test'], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
	}

	public function testSuperAdminCreateValidationAndStatusCodes(): void
	{
		$superAdmin = $this->createUser(['ROLE_SUPER_ADMIN']);
		$authHeaders = $this->authenticateBearer($superAdmin);

		// HTTP layer enforces IS_AUTHENTICATED_RECENTLY on bearer tokens without recent auth timestamp.
		$this->client->request(
			'POST',
			'/api/admin/site-blueprints/blog/create-site',
			server: array_merge($authHeaders, ['CONTENT_TYPE' => 'application/json']),
			content: json_encode(['name' => 'Needs Reauth', 'domain' => 'reauth.example.test'], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
		$reauthPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('reauthentication_required', $reauthPayload['code'] ?? null);

		// Exercise controller status codes (404/400/422/201/409) as an authenticated super admin.
		$container = static::getContainer();
		$tokenStorage = $container->get('security.token_storage');
		$tokenStorage->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($superAdmin, 'main', ['ROLE_SUPER_ADMIN']));
		$controller = $container->get(\iikiti\CMS\Controller\Api\Admin\SiteBlueprintController::class);
		$registry = $container->get(\iikiti\CMS\Transfer\Blueprint\SiteBlueprintRegistry::class);
		$provisioner = $container->get(\iikiti\CMS\Transfer\Blueprint\SiteBlueprintProvisioner::class);

		$callCreate = static function (string $slug, string $body) use ($controller, $registry, $provisioner): Response {
			$req = \Symfony\Component\HttpFoundation\Request::create(
				'/api/admin/site-blueprints/'.$slug.'/create-site',
				'POST',
				server: ['CONTENT_TYPE' => 'application/json'],
				content: $body,
			);

			return $controller->createSite($slug, $req, $registry, $provisioner);
		};

		// 404 unknown slug
		$res = $callCreate('does-not-exist', json_encode(['name' => 'X', 'domain' => 'x.example.test'], JSON_THROW_ON_ERROR));
		self::assertSame(Response::HTTP_NOT_FOUND, $res->getStatusCode());

		// 400 malformed JSON
		$res = $callCreate('blog', '{not-json');
		self::assertSame(Response::HTTP_BAD_REQUEST, $res->getStatusCode());

		// 422 non-array plugins
		$res = $callCreate('blog', json_encode(['name' => 'X', 'domain' => 'x.example.test', 'plugins' => 'iikiti-feeds'], JSON_THROW_ON_ERROR));
		self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $res->getStatusCode());

		// 422 disallowed plugin
		$res = $callCreate('blog', json_encode(['name' => 'X', 'domain' => 'bp-disallowed.example.test', 'plugins' => ['iikiti-storage-s3']], JSON_THROW_ON_ERROR));
		self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $res->getStatusCode());

		// 201 happy path (and explicit empty plugins array)
		$domain = 'bp-http-'.bin2hex(random_bytes(3)).'.example.test';
		$res = $callCreate('blog', json_encode(['name' => 'HTTP Blog', 'domain' => $domain, 'plugins' => []], JSON_THROW_ON_ERROR));
		self::assertSame(Response::HTTP_CREATED, $res->getStatusCode(), (string) $res->getContent());
		$created = json_decode((string) $res->getContent(), true, 512, JSON_THROW_ON_ERROR);
		$this->createdSiteIds[] = (int) $created['siteId'];
		self::assertSame([], $created['activatedPlugins']);

		// 409 duplicate domain
		$res = $callCreate('blog', json_encode(['name' => 'Dup', 'domain' => $domain, 'plugins' => []], JSON_THROW_ON_ERROR));
		self::assertSame(Response::HTTP_CONFLICT, $res->getStatusCode());
	}

	/**
	 * @return array<string, string>
	 */
	private function authenticateBearer(User $user): array
	{
		$this->client->loginUser($user, 'main');
		$this->client->request('POST', '/api/auth/session-token', server: [
			'HTTP_HOST' => $this->siteHost,
			'HTTP_X_SITE_HOST' => $this->siteHost,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertResponseIsSuccessful();
		$data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

		return [
			'HTTP_X_AUTH_TOKEN' => (string) $data['token'],
			'HTTP_X_SITE_HOST' => $this->siteHost,
			'HTTP_HOST' => $this->siteHost,
			'HTTP_ACCEPT' => 'application/json',
		];
	}

	/**
	 * @param list<string> $roles
	 */
	private function createUser(array $roles): User
	{
		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperty('username', 'bp_http_'.bin2hex(random_bytes(4)));
		$user->setProperty('roles', ['0' => $roles]);
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdUserIds[] = (int) $user->getId();

		return $user;
	}

	private function cleanupSite(int $siteId): void
	{
		$objectIds = array_map('intval', $this->connection->fetchFirstColumn(
			$this->sql('SELECT id FROM objects WHERE site_id = :siteId'),
			['siteId' => $siteId],
		));
		foreach (['page_route_paths', 'custom_content_route_paths', 'taxonomy_slug_registry', 'taxonomy_term_slug_registry', 'content_type_slug_registry', 'navigation_menu_slug_registry', 'navigation_menu_location_registry'] as $table) {
			$this->connection->executeStatement($this->sql(sprintf('DELETE FROM %s WHERE site_id = :siteId', $table)), ['siteId' => $siteId]);
		}
		if ([] !== $objectIds) {
			$this->connection->executeStatement($this->sql('DELETE FROM object_taxonomy_terms WHERE object_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
			$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
			$this->connection->executeStatement($this->sql('DELETE FROM content_revision_heads WHERE target_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
		}
		$this->connection->executeStatement($this->sql('DELETE FROM content_revision_heads WHERE target_type = :siteHome AND target_id = :targetId'), ['siteHome' => 'site_home', 'targetId' => $siteId]);
		$this->connection->executeStatement($this->sql("DELETE FROM content_revisions WHERE kind = 'autosave' AND (site_id = :siteId OR (site_id = 0 AND target_type = :siteHome AND target_id = :targetId))"), ['siteId' => $siteId, 'siteHome' => 'site_home', 'targetId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM site_transfer_table_row_map WHERE destination_site_id = :siteId'), ['siteId' => (string) $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM site_transfer_object_map WHERE destination_site_id = :siteId'), ['siteId' => (string) $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE site_id = :siteId'), ['siteId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id = :siteId'), ['siteId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE id = :siteId AND type = :siteType'), ['siteId' => $siteId, 'siteType' => 'site']);
	}

	private function sql(string $sql): string
	{
		return $this->tableNames->qualifySql($sql);
	}
}
