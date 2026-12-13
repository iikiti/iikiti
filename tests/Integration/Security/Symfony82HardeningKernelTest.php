<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Security;

use ApiPlatform\Metadata\Post as ApiPost;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\FirewallRulePackActivationResource;
use iikiti\CMS\ApiResource\PluginConfigurationOperation;
use iikiti\CMS\ApiResource\SiteGroupResource;
use iikiti\CMS\Batch\BatchAccessPolicy;
use iikiti\CMS\Command\Security\RotateApplicationKeysCommand;
use iikiti\CMS\Controller\Api\Admin\SiteTransferController;
use iikiti\CMS\Controller\Api\SessionApiTokenController;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\Subscriber\AssetUsageIndexSubscriber;
use iikiti\CMS\MessageHandler\CheckExpiringDigitalAssetsHandler;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Security\AccessHandler;
use iikiti\CMS\Security\Firewall\Bot\FirewallAutomationKeyRotator;
use iikiti\CMS\Security\Firewall\FirewallRulePackStore;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimiterManager;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Service\CspNonceProvider;
use iikiti\CMS\Service\ResponseHeaderApplicator;
use iikiti\CMS\State\Processor\FirewallRulePackActivationProcessor;
use iikiti\CMS\State\Processor\FirewallTrustedAutomationProcessor;
use iikiti\CMS\State\Processor\PluginConfigurationProcessor;
use iikiti\CMS\State\Processor\PluginProcessor;
use iikiti\CMS\State\Processor\RoleProcessor;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Transfer\SiteTransferImportService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Notifier\AdminRecipientsProviderInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class Symfony82HardeningKernelTest extends WebTestCase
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
		self::resetSiteRegistry();
		parent::tearDown();
	}

	private static function resetSiteRegistry(): void
	{
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
	}

	public function testContainerWiringForSudoModeLocksRateLimiterRotatorCsrfAndCspNonce(): void
	{
		$container = static::getContainer();

		foreach ([
			PluginProcessor::class,
			PluginConfigurationProcessor::class,
			RoleProcessor::class,
			FirewallRulePackActivationProcessor::class,
			FirewallTrustedAutomationProcessor::class,
		] as $processorClass) {
			$processor = $container->get($processorClass);
			$sudoProp = new \ReflectionProperty($processor, 'sudoMode');
			self::assertInstanceOf(SudoModeGuard::class, $sudoProp->getValue($processor), sprintf('%s must receive non-null SudoModeGuard from DI.', $processorClass));
		}

		self::assertTrue($container->has('lock.rate_limiter.factory'));
		$rateLimitLockFactory = $container->get('lock.rate_limiter.factory');
		$rateLimiterManager = $container->get(FirewallRateLimiterManager::class);
		$builder = new \ReflectionProperty($rateLimiterManager, 'builder')->getValue($rateLimiterManager);
		$injectedFactory = new \ReflectionProperty($builder, 'lockFactory')->getValue($builder);
		self::assertSame($rateLimitLockFactory, $injectedFactory, 'FirewallRateLimiterManager must use lock.rate_limiter.factory instead of default DB advisory lock.');

		$rotateCommand = $container->get(RotateApplicationKeysCommand::class);
		$rotators = new \ReflectionProperty($rotateCommand, 'rotators')->getValue($rotateCommand);
		$hasFirewallRotator = false;
		foreach ($rotators as $rotator) {
			if ($rotator instanceof FirewallAutomationKeyRotator) {
				$hasFirewallRotator = true;
				break;
			}
		}
		self::assertTrue($hasFirewallRotator, 'FirewallAutomationKeyRotator must be wired into RotateApplicationKeysCommand.');

		$sessionController = $container->get(SessionApiTokenController::class);
		self::assertInstanceOf(
			CsrfTokenManagerInterface::class,
			new \ReflectionProperty($sessionController, 'csrfTokens')->getValue($sessionController),
		);

		$applicator = $container->get(ResponseHeaderApplicator::class);
		$nonceProvider = $container->get(CspNonceProvider::class);
		self::assertSame($nonceProvider, new \ReflectionProperty($applicator, 'nonces')->getValue($applicator));

		$expiryHandler = $container->get(CheckExpiringDigitalAssetsHandler::class);
		self::assertInstanceOf(
			AdminRecipientsProviderInterface::class,
			new \ReflectionProperty($expiryHandler, 'adminRecipients')->getValue($expiryHandler),
		);

		$emailChannel = $container->get('notifier.channel.email');
		$from = new \ReflectionProperty($emailChannel, 'from')->getValue($emailChannel);
		self::assertSame('no-reply@localhost', is_object($from) && method_exists($from, 'toString') ? $from->toString() : (string) $from);
	}

	public function testEntityExistsRejectsNonNumericSiteIdWithoutPostgreSql500(): void
	{
		$validator = self::getService(ValidatorInterface::class);

		$pluginViolations = $validator->validate(new PluginConfigurationOperation(slug: 'demo', siteId: 'abc'));
		self::assertGreaterThan(0, count($pluginViolations));
		self::assertSame('Site ID must be a positive integer.', (string) $pluginViolations->get(0)->getMessage());

		$pluginOverflow = $validator->validate(new PluginConfigurationOperation(slug: 'demo', siteId: '9999999999999999999'));
		self::assertGreaterThan(0, count($pluginOverflow));
		self::assertSame('Site ID must be a positive integer.', (string) $pluginOverflow->get(0)->getMessage());

		self::assertCount(0, $validator->validate(new PluginConfigurationOperation(slug: 'demo', siteId: null)));

		$groupViolations = $validator->validate(new SiteGroupResource(name: 'g', label: 'Group', siteIds: ['abc']));
		self::assertGreaterThan(0, count($groupViolations));
		self::assertSame('Site ID must be a positive integer.', (string) $groupViolations->get(0)->getMessage());

		$groupOverflow = $validator->validate(new SiteGroupResource(name: 'g', label: 'Group', siteIds: ['9999999999999999999']));
		self::assertGreaterThan(0, count($groupOverflow));
		self::assertSame('Site ID must be a positive integer.', (string) $groupOverflow->get(0)->getMessage());

		self::assertCount(0, $validator->validate(new SiteGroupResource(name: 'g', label: 'Group', siteIds: [])));
	}

	public function testCsrfProtectedPostLogoutEnforcesMethodAndCsrfAndHandlesJsonAndHtml(): void
	{
		$this->client->request('GET', '/api/auth/logout');
		self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);

		$siteHost = 'hardening-test.example.test';
		$this->ensureSite($siteHost);
		$user = $this->createUser('logout-user-'.bin2hex(random_bytes(4)), [0 => ['ROLE_SUPER_ADMIN']]);

		$this->client->loginUser($user, 'main');
		$this->client->request('POST', '/api/auth/session-token', server: [
			'HTTP_HOST' => $siteHost,
			'HTTP_X_SITE_HOST' => $siteHost,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertResponseIsSuccessful();
		$sessionPayload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
		$csrf = $sessionPayload['logoutCsrfToken'] ?? '';
		$issuedSecret = $sessionPayload['token'] ?? '';
		self::assertIsString($csrf);
		self::assertNotSame('', $csrf);
		self::assertIsString($issuedSecret);
		self::assertNotSame('', $issuedSecret);

		// Valid CSRF token with Accept: application/json -> 204 No Content, revokes DB ApiToken,
		// and invalidates the Symfony session.
		$this->client->request('POST', '/api/auth/logout', ['_csrf_token' => $csrf], server: [
			'HTTP_HOST' => $siteHost,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

		$tokenRepo = self::getService(ApiTokenRepository::class);
		self::assertNull($tokenRepo->findOneBy(['token' => $issuedSecret], options: ['cache' => false]));

		$this->client->request('POST', '/api/auth/session-token', server: [
			'HTTP_HOST' => $siteHost,
			'HTTP_X_SITE_HOST' => $siteHost,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

		// Re-authenticate with a clean session cookie jar for invalid/missing CSRF & HTML redirect checks.
		$this->client->getCookieJar()->clear();
		$this->client->loginUser($user, 'main');
		$this->client->request('POST', '/api/auth/session-token', server: [
			'HTTP_HOST' => $siteHost,
			'HTTP_X_SITE_HOST' => $siteHost,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertResponseIsSuccessful();
		$sessionPayload2 = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
		$csrf2 = (string) ($sessionPayload2['logoutCsrfToken'] ?? '');
		self::assertNotSame('', $csrf2);

		// Missing and invalid CSRF tokens must be rejected by LogoutListener while leaving the session intact.
		foreach ([[], ['_csrf_token' => 'bad-csrf']] as $invalidBody) {
			$this->client->catchExceptions(false);
			try {
				$this->client->request('POST', '/api/auth/logout', $invalidBody, server: [
					'HTTP_HOST' => $siteHost,
					'HTTP_ACCEPT' => 'application/json',
				]);
				self::fail('Expected LogoutException for missing/invalid logout CSRF token.');
			} catch (LogoutException $exception) {
				self::assertSame('Invalid CSRF token.', $exception->getMessage());
			} finally {
				if (PHP_SESSION_ACTIVE === session_status()) {
					session_write_close();
				}
				$this->client->catchExceptions(true);
			}
		}

		// Session still valid after rejected CSRF logout attempts.
		$this->client->request('POST', '/api/auth/session-token', server: [
			'HTTP_HOST' => $siteHost,
			'HTTP_X_SITE_HOST' => $siteHost,
			'HTTP_ACCEPT' => 'application/json',
		]);
		self::assertResponseIsSuccessful();

		// Valid CSRF token on HTML request -> 302 redirect to /.
		$this->client->request('POST', '/api/auth/logout', ['_csrf_token' => $csrf2], server: ['HTTP_HOST' => $siteHost]);
		self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
		self::assertSame('/', $this->client->getResponse()->headers->get('Location'));
	}

	public function testSudoModeWithRealAuthenticatedVoterAndAccessHandler(): void
	{
		$admin = $this->createUser('sudo-admin-'.bin2hex(random_bytes(4)), [0 => ['ROLE_SUPER_ADMIN']]);
		$nonAdmin = $this->createUser('plain-user-'.bin2hex(random_bytes(4)));
		$application = $this->entityManager->getRepository(Application::class)->findOneBy([]);
		$siteHost = 'hardening-sudo.example.test';
		$site = $this->ensureSite($siteHost, $application);
		$resolvedAppId = (string) ($site->getProperties()->get('application')?->getValue() ?? $application?->getId() ?? '1');

		// Browser/session request to /api/public/sites/{siteHost}/assets/... without X-AUTH-TOKEN must resolve site
		// cleanly in SiteRegistry (never failing with 403 "A site-scoped API credential is required.").
		$publicSiteRequest = Request::create('https://ignored.example/api/public/sites/'.$siteHost.'/assets/'.str_repeat('0', 64).'/original');
		$publicSiteRequest->attributes->set('_route', 'api_public_site_asset_file');
		$publicSiteRequest->attributes->set('siteHost', $siteHost);
		/** @var RequestStack $requestStack */
		$requestStack = static::getContainer()->get(RequestStack::class);
		$requestStack->push($publicSiteRequest);
		try {
			self::resetSiteRegistry();
			self::getService(SiteRegistry::class)->initializeForRequest();
			self::assertSame($site->getId(), SiteRegistry::getCurrent()->getId());
		} finally {
			$requestStack->pop();
			self::resetSiteRegistry();
		}

		$nullProofSecret = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$this->persistApiToken($admin, $nullProofSecret, []);

		$staleSecret = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$staleToken = $this->persistApiToken($admin, $staleSecret, [AuthenticationMethod::PASSWORD => time() - 7200]);

		$freshSecret = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$this->persistApiToken($admin, $freshSecret, [AuthenticationMethod::PASSWORD => time()]);

		// Missing proofs + stale proof hitting IS_AUTHENTICATED_RECENTLY controller -> 403 reauthentication_required
		foreach ([$nullProofSecret, $staleSecret] as $deniedSecret) {
			$this->client->request(
				'PUT',
				'/api/admin/applications/'.$resolvedAppId.'/headers',
				server: [
					'HTTP_X_AUTH_TOKEN' => $deniedSecret,
					'HTTP_HOST' => $siteHost,
					'HTTP_ACCEPT' => 'application/json',
				],
				content: json_encode(['rules' => []], JSON_THROW_ON_ERROR),
			);
			self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
			$deniedBody = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
			self::assertSame('reauthentication_required', $deniedBody['code'] ?? null);
			self::assertSame('/login', $deniedBody['reauthUrl'] ?? null);
		}

		// Verify AccessHandler does NOT attach reauthentication_required to ordinary 403 denials.
		$nonAdminSecret = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$this->persistApiToken($nonAdmin, $nonAdminSecret, [AuthenticationMethod::PASSWORD => time()]);
		$this->client->request(
			'PUT',
			'/api/admin/applications/'.$resolvedAppId.'/headers',
			server: [
				'HTTP_X_AUTH_TOKEN' => $nonAdminSecret,
				'HTTP_HOST' => $siteHost,
				'HTTP_ACCEPT' => 'application/json',
			],
			content: json_encode(['rules' => []], JSON_THROW_ON_ERROR),
		);
		self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
		$plain403 = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
		self::assertNotSame('reauthentication_required', $plain403['code'] ?? null);

		// Confirm AccessHandler exists and fresh proof passes IS_AUTHENTICATED_RECENTLY gate with 200 OK.
		self::assertInstanceOf(AccessHandler::class, static::getContainer()->get(AccessHandler::class));
		self::assertNotSame($staleToken->getToken(), $freshSecret);
		$this->client->request(
			'PUT',
			'/api/admin/applications/'.$resolvedAppId.'/headers',
			server: [
				'HTTP_X_AUTH_TOKEN' => $freshSecret,
				'HTTP_HOST' => $siteHost,
				'HTTP_ACCEPT' => 'application/json',
			],
			content: json_encode(['rules' => []], JSON_THROW_ON_ERROR),
		);
		self::assertResponseIsSuccessful();
	}

	public function testContendedLocksReturnConflictWithoutCallingReleaseOnRealServices(): void
	{
		$container = static::getContainer();
		$admin = $this->createUser('lock-admin-'.bin2hex(random_bytes(4)), [0 => ['ROLE_SUPER_ADMIN']]);
		$tokenStorage = $container->get('security.token_storage');
		self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class, $tokenStorage);
		$tokenStorage->setToken(new UsernamePasswordToken($admin, 'main', ['ROLE_SUPER_ADMIN']));

		$job = new BatchJob('import', 'site_transfer_import', 1, $admin->getId(), 3, true);
		$job->setStatus(BatchJob::STATUS_PAUSED);
		$emStub = self::createStub(EntityManagerInterface::class);
		$emStub->method('find')->willReturn($job);

		$contendedLock = $this->createMock(SharedLockInterface::class);
		$contendedLock->expects(self::exactly(2))->method('acquire')->with(false)->willReturn(false);
		$contendedLock->expects(self::never())->method('release');
		$contendedFactory = self::createStub(LockFactory::class);
		$contendedFactory->method('createLock')->willReturn($contendedLock);

		$transferController = self::getService(SiteTransferController::class);
		$conflict = $transferController->refreshImportCredentials(
			10,
			Request::create('/api/admin/site-transfer/imports/10/credentials', 'POST', content: '{"sourceToken":"x"}'),
			$emStub,
			self::getService(BatchAccessPolicy::class),
			self::getService(SiteTransferImportService::class),
			$contendedFactory,
		);
		self::assertSame(Response::HTTP_CONFLICT, $conflict->getStatusCode());

		$admin = self::createStub(\iikiti\CMS\Entity\Object\User::class);
		$admin->method('getGlobalRoles')->willReturn([new \iikiti\CMS\Enum\EnumCase('SUPER_ADMIN', 'ROLE_SUPER_ADMIN')]);
		$securityStub = self::createStub(\Symfony\Bundle\SecurityBundle\Security::class);
		$securityStub->method('getUser')->willReturn($admin);
		$scopeGuard = new \iikiti\CMS\Security\Firewall\FirewallAdminScopeGuard(
			$securityStub,
			new \iikiti\CMS\Security\SiteAccessPolicy(
				self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class),
				new \Symfony\Component\Security\Core\Role\RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
			),
		);

		$processor = new FirewallRulePackActivationProcessor(
			self::getService(FirewallRulePackStore::class),
			null,
			$contendedFactory,
			null,
			$scopeGuard,
		);
		$this->expectException(ConflictHttpException::class);
		$processor->process(new FirewallRulePackActivationResource(key: 'core-owasp', version: '1.0.0'), new ApiPost(), ['key' => 'core-owasp']);
	}

	private function ensureSite(string $domain, ?Application $application = null): Site
	{
		$usageSubscriber = static::getContainer()->get(AssetUsageIndexSubscriber::class);
		$processingProp = new \ReflectionProperty($usageSubscriber, 'processing');
		$processingProp->setValue($usageSubscriber, true);
		try {
			if (null === $application) {
				$application = $this->entityManager->getRepository(Application::class)->findOneBy([]);
			}
			if (!$application instanceof Application) {
				$application = new Application();
				$application->setSiteId(0);
				$application->setCreatorId(0);
				$application->setCreatedDate(new \DateTimeImmutable());
				$application->setProperties(new ArrayCollection());
				$application->setProperty('name', 'Hardening Test App');
				$this->entityManager->persist($application);
				$this->entityManager->flush();
			}

			$site = new Site();
			$site->setProperties(new ArrayCollection());
			$site->setSiteId(0);
			$site->setCreatorId(0);
			$site->setCreatedDate(new \DateTimeImmutable());
			$site->setProperty('name', 'Hardening Test Site');
			$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $domain);
			$site->setProperty('application', (string) $application->getId());
			$this->entityManager->persist($site);
			$this->entityManager->flush();

			return $site;
		} finally {
			$processingProp->setValue($usageSubscriber, false);
		}
	}

	/** @param array<int|string, list<string>> $roles */
	private function createUser(string $username, array $roles = []): User
	{
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable());
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', $username);
		if ([] !== $roles) {
			$user->setProperty('roles', $roles);
		}
		$this->entityManager->persist($user);
		$this->entityManager->flush();

		return $user;
	}

	/** @param array<string, int> $proofs */
	private function persistApiToken(User $user, string $secret, array $proofs): ApiToken
	{
		if (!$this->entityManager->contains($user) && null !== $user->getId()) {
			$user = $this->entityManager->find(User::class, $user->getId()) ?? $user;
		}
		$now = new \DateTimeImmutable();
		$token = new ApiToken();
		$token->setSiteId(0);
		$token->setCreatorId(0);
		$token->setCreatedDate($now);
		$token->setProperties(new ArrayCollection());
		$token->setToken($secret);
		$token->setUser($user);
		$token->setExpiresAt($now->modify('+30 minutes'));
		$token->setAuthenticationProofs($proofs);
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return $token;
	}
}
