<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Security;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AuditLogEntry;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class ImpersonationFlowTest extends WebTestCase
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

	public function testSudoStartReadOnlyEnforcementAuditAndExitLifecycle(): void
	{
		$host = 'imp-'.uniqid().'.test';
		$this->persistSite($host);
		$superAdmin = $this->persistUser('imp_super_'.uniqid(), [0 => ['ROLE_SUPER_ADMIN']]);
		$editor = $this->persistUser('imp_editor_'.uniqid(), [0 => ['ROLE_EDITOR']]);

		$staleToken = $this->persistApiToken($superAdmin, []);
		$sudoToken = $this->persistApiToken($superAdmin, ['pwd' => time()]);

		// Without Sudo Mode, start must fail with 403 reauthentication_required.
		$this->client->request(
			'POST',
			'/api/admin/security/impersonation/start',
			[],
			[],
			[
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $staleToken,
				'CONTENT_TYPE' => 'application/json',
				'HTTP_ACCEPT' => 'application/json',
			],
			json_encode([
				'targetUserId' => $editor->getId(),
				'reason' => 'Testing sudo gate',
				'ttlSeconds' => 300,
			], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
		$staleBody = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('reauthentication_required', $staleBody['code'] ?? null);

		// With Sudo Mode, start succeeds and returns impersonation token + context.
		$this->client->request(
			'POST',
			'/api/admin/security/impersonation/start',
			[],
			[],
			[
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $sudoToken,
				'CONTENT_TYPE' => 'application/json',
				'HTTP_ACCEPT' => 'application/json',
			],
			json_encode([
				'targetUserId' => $editor->getId(),
				'reason' => 'Support ticket #42',
				'ttlSeconds' => 300,
			], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
		$started = json_decode((string) $this->client->getResponse()->getContent(), true);
		$impApiToken = (string) ($started['apiToken'] ?? '');
		$sessionId = (int) ($started['impersonation']['sessionId'] ?? 0);
		self::assertNotSame('', $impApiToken);
		self::assertGreaterThan(0, $sessionId);

		// GET /status with impersonation token returns active context with no-store.
		$this->client->request('GET', '/api/admin/security/impersonation/status', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $impApiToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$statusBody = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertTrue($statusBody['active']);
		self::assertSame($editor->getUsername(), $statusBody['targetUsername']);
		self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

		// Mutations during impersonation must be rejected with 403 impersonation_read_only.
		$this->client->request(
			'POST',
			'/api/admin/security/impersonation/start',
			[],
			[],
			[
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $impApiToken,
				'CONTENT_TYPE' => 'application/json',
				'HTTP_ACCEPT' => 'application/json',
			],
			json_encode(['targetUserId' => $superAdmin->getId(), 'reason' => 'Nested'], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
		$blockedBody = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertSame('impersonation_read_only', $blockedBody['code'] ?? null);

		// Exit ends session and revokes bound ApiToken.
		$this->client->request('POST', '/api/admin/security/impersonation/exit', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $impApiToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$exitBody = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertTrue($exitBody['ended']);

		// Reusing the exited impersonation token must return 401.
		$this->client->request('GET', '/api/admin/security/impersonation/status', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $impApiToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());

		// Audit log recorded impersonation_started and impersonation_ended attributed to real actor.
		$auditRepo = $this->entityManager->getRepository(AuditLogEntry::class);
		$startedEntry = $auditRepo->findOneBy(['action' => 'impersonation_started', 'objectId' => $editor->getId()]);
		self::assertInstanceOf(AuditLogEntry::class, $startedEntry);
		self::assertSame($superAdmin->getUsername(), $startedEntry->getUsernameSnapshot());

		$endedEntry = $auditRepo->findOneBy(['action' => 'impersonation_ended', 'objectId' => $editor->getId()]);
		self::assertInstanceOf(AuditLogEntry::class, $endedEntry);
		self::assertSame($superAdmin->getUsername(), $endedEntry->getUsernameSnapshot());

		// Sessions list requires global ROLE_SUPER_ADMIN and returns recent session.
		$this->client->request('GET', '/api/admin/security/impersonation/sessions', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $sudoToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$sessionsBody = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertNotEmpty($sessionsBody['items'] ?? []);

		// Start a second session and revoke it via POST /sessions/{id}/revoke.
		$this->client->request(
			'POST',
			'/api/admin/security/impersonation/start',
			[],
			[],
			[
				'HTTP_HOST' => $host,
				'HTTP_X_AUTH_TOKEN' => $sudoToken,
				'CONTENT_TYPE' => 'application/json',
				'HTTP_ACCEPT' => 'application/json',
			],
			json_encode(['targetUserId' => $editor->getId(), 'reason' => 'Revoke test', 'ttlSeconds' => 300], JSON_THROW_ON_ERROR),
		);
		self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
		$second = json_decode((string) $this->client->getResponse()->getContent(), true);
		$secondSessionId = (int) $second['impersonation']['sessionId'];
		$secondActivation = (string) $second['activationToken'];

		// One-time activation token can be consumed exactly once.
		$manager = self::getService(\iikiti\CMS\Security\Impersonation\ImpersonationManager::class);
		self::assertNotNull($manager->verifyActivationToken($secondActivation, $superAdmin));
		self::assertNull($manager->verifyActivationToken($secondActivation, $superAdmin));

		$this->client->request('POST', '/api/admin/security/impersonation/sessions/'.$secondSessionId.'/revoke', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $sudoToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
		$revokeBody = json_decode((string) $this->client->getResponse()->getContent(), true);
		self::assertTrue($revokeBody['revoked']);

		// Re-revoking an already ended session returns 404.
		$this->client->request('POST', '/api/admin/security/impersonation/sessions/'.$secondSessionId.'/revoke', [], [], [
			'HTTP_HOST' => $host,
			'HTTP_X_AUTH_TOKEN' => $sudoToken,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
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

	/**
	 * @param array<string, int> $proofs
	 */
	private function persistApiToken(User $user, array $proofs): string
	{
		$raw = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setProperties(new ArrayCollection());
		$token->setSiteId(0);
		$token->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$token->setToken($raw);
		$token->setUser($user);
		$token->setExpiresAt(new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC')));
		if ([] !== $proofs) {
			$token->setAuthenticationProofs($proofs);
		}
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return $raw;
	}
}
