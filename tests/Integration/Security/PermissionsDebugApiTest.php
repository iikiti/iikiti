<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Security;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class PermissionsDebugApiTest extends WebTestCase
{
	use ContainerServiceTrait;

	private KernelBrowser $client;
	private EntityManagerInterface $entityManager;

	protected function setUp(): void
	{
		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->entityManager->getConnection()->beginTransaction();
	}

	protected function tearDown(): void
	{
		if (isset($this->entityManager) && $this->entityManager->getConnection()->isTransactionActive()) {
			$this->entityManager->getConnection()->rollBack();
		}
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testMatrixAndExplainEndpointsWorkForSuperAdminAndDenySiteAdminGlobalAccess(): void
	{
		$host = 'dbg-'.uniqid().'.test';
		$site = $this->persistSite($host);
		$superAdmin = $this->persistUser('dbg_super_'.uniqid(), [0 => ['ROLE_SUPER_ADMIN']]);
		$editor = $this->persistUser('dbg_editor_'.uniqid(), [0 => ['ROLE_EDITOR']]);
		$siteAdmin = $this->persistUser('dbg_site_admin_'.uniqid(), [(int) $site->getId() => ['ROLE_ADMIN']]);

		$superToken = $this->persistApiToken($superAdmin);
		$siteAdminToken = $this->persistApiToken($siteAdmin);

		$this->client->request('GET', '/api/admin/security/permissions/matrix?siteId=0&userId='.$editor->getId(), [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $superToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$matrix = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertIsArray($matrix);
		self::assertSame(0, $matrix['siteId']);
		self::assertArrayHasKey('roles', $matrix);
		self::assertArrayHasKey('userGroups', $matrix);
		self::assertSame($editor->getUsername(), $matrix['highlightUser']['username']);

		$this->client->request(
			'POST',
			'/api/admin/security/permissions/explain',
			[],
			[],
			[
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $superToken,
				'CONTENT_TYPE' => 'application/json',
				'HTTP_ACCEPT' => 'application/json',
			],
			json_encode([
				'userId' => $editor->getId(),
				'siteId' => 0,
				'objectType' => 'Page',
				'action' => 'read',
				'simulatedAuthState' => 'authenticated',
			], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$explain = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertIsArray($explain);
		self::assertArrayHasKey('verdict', $explain);
		self::assertCount(9, $explain['steps']);

		// Site-scoped admin must be denied access to global (siteId=0) matrix.
		$this->client->request('GET', '/api/admin/security/permissions/matrix?siteId=0', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $siteAdminToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());

		// Site-scoped admin omitting siteId defaults to their manageable site.
		$this->client->request('GET', '/api/admin/security/permissions/matrix', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $siteAdminToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$ownMatrix = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame((int) $site->getId(), $ownMatrix['siteId']);
		self::assertFalse($ownMatrix['isGlobalAdmin']);
		self::assertFalse($ownMatrix['canImpersonate']);

		// Site-scoped admin must NOT be allowed to inspect a global-roled user (editor has roles[0]).
		$this->client->request('GET', '/api/admin/security/permissions/matrix?siteId='.$site->getId().'&userId='.$editor->getId(), [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $siteAdminToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());

		// Objects autocomplete must work for page, template, reusableblock, and digitalassetfolder.
		foreach (['page', 'template', 'reusableblock', 'digitalassetfolder'] as $objType) {
			$this->client->request('GET', '/api/admin/security/permissions/objects?objectType='.$objType.'&siteId='.$site->getId(), [], [], [
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $superToken,
				'HTTP_ACCEPT' => 'application/json',
			]);
			self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
			$objects = json_decode((string) $this->client->getResponse()->getContent(), true);
			self::assertIsArray($objects['items'] ?? null);
		}
	}

	private function persistSite(string $domain): Site
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$app = new Application();
		$app->setSiteId(0);
		$app->setCreatorId(0);
		$app->setCreatedDate($now);
		$app->setProperties(new ArrayCollection());
		$app->setProperty('name', 'Test App');
		$this->entityManager->persist($app);
		$this->entityManager->flush();

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $domain);
		$site->setProperty('name', 'Test Site');
		$site->setProperty('application', $app->getId());
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		return $site;
	}

	/**
	 * @param array<int, list<string>> $roles
	 */
	private function persistUser(string $username, array $roles): User
	{
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperty('username', $username);
		$user->setProperty('password', '$2y$04$invalidhashfortestingonly');
		$user->setProperty('roles', $roles);
		$user->setAccountStatus(User::ACCOUNT_STATUS_ACTIVE);
		$this->entityManager->persist($user);
		$this->entityManager->flush();

		return $user;
	}

	private function persistApiToken(User $user): string
	{
		$raw = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setProperties(new ArrayCollection());
		$token->setSiteId(0);
		$token->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$token->setToken($raw);
		$token->setUser($user);
		$token->setExpiresAt(new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC')));
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return $raw;
	}
}
