<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use ApiPlatform\Metadata\Post as ApiPost;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Api\ApiSessionTokenProvider;
use iikiti\CMS\Api\BusinessApiClient;
use iikiti\CMS\Async\FiberTaskRunner;
use iikiti\CMS\Controller\Api\Admin\DigitalAssetController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ExternalDigitalAsset;
use iikiti\CMS\Entity\Object\FirewallTrustedAutomation;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Maintenance\BackgroundQueueRunner;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\DigitalAssetVersionRepository;
use iikiti\CMS\Repository\FirewallIpBanRepository;
use iikiti\CMS\Repository\Object\FirewallIpRuleRepository;
use iikiti\CMS\Repository\Object\FirewallTrustedAutomationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\Firewall\Bot\FirewallAutomationKeyring;
use iikiti\CMS\Security\Firewall\Bot\FirewallAutomationKeyRotator;
use iikiti\CMS\Security\Firewall\Bot\FirewallAutomationSecretCipher;
use iikiti\CMS\Security\Firewall\Dos\FirewallAnomalyDetector;
use iikiti\CMS\Security\Firewall\Dos\FirewallAutoBanManager;
use iikiti\CMS\Security\Firewall\FirewallFeedbackSubscriber;
use iikiti\CMS\Security\Firewall\FirewallRequestSubscriber;
use iikiti\CMS\Security\Firewall\Ip\FirewallIpRuleStore;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimiterManager;
use iikiti\CMS\Security\GuestApiTokenManager;
use iikiti\CMS\Service\AssetSignedUrlService;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Service\DigitalAssetSerializer;
use iikiti\CMS\Service\DigitalAssetVersionManager;
use iikiti\CMS\StateMachine\AssetProcessingStateMachine;
use iikiti\CMS\Storage\AssetMimeTypeDefinition;
use iikiti\CMS\Storage\AssetMimeTypeProviderInterface;
use iikiti\CMS\Storage\AssetMimeTypeRegistry;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\CMS\Storage\CoreAssetMimeTypeProvider;
use iikiti\CMS\Web\BlockEditor\PublicPageApiProxy;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class Symfony82ReviewFixesTest extends TestCase
{
	public function testFirewallAutomationKeyRotatorRotatesLegacyAndOldKeySkipsActiveAndInvalidatesCache(): void
	{
		$keyV1 = base64_encode(str_repeat('a', 32));
		$keyV2 = base64_encode(str_repeat('b', 32));

		$legacyCipher = new FirewallAutomationSecretCipher('legacy-secret');
		$keyringV1 = new FirewallAutomationKeyring(['k1' => $keyV1], 'k1');
		$cipherV1 = new FirewallAutomationSecretCipher('legacy-secret', $keyringV1, true);
		$keyringV2 = new FirewallAutomationKeyring(['k1' => $keyV1, 'k2' => $keyV2], 'k2');
		$cipherV2 = new FirewallAutomationSecretCipher('legacy-secret', $keyringV2, true);

		$legacyAuto = new FirewallTrustedAutomation();
		$legacyAuto->setHandle('legacy-hook');
		$legacyAuto->setAuthMode('hmac');
		$legacyAuto->setSiteId(7);
		$legacyAuto->setSecretMaterial($legacyCipher->encryptHmacSecret('secret-one'));

		$v1Auto = new FirewallTrustedAutomation();
		$v1Auto->setHandle('v1-hook');
		$v1Auto->setAuthMode('hmac');
		$v1Auto->setSiteId(7);
		$v1Auto->setSecretMaterial($cipherV1->encryptHmacSecret('secret-two', 'site:7'));

		$v2Auto = new FirewallTrustedAutomation();
		$v2Auto->setHandle('v2-hook');
		$v2Auto->setAuthMode('hmac');
		$v2Auto->setSiteId(7);
		$alreadyActive = $cipherV2->encryptHmacSecret('secret-three', 'site:7');
		$v2Auto->setSecretMaterial($alreadyActive);

		$repo = $this->createStub(FirewallTrustedAutomationRepository::class);
		$repo->method('findBy')->willReturn([$legacyAuto, $v1Auto, $v2Auto]);

		$cache = $this->createMock(DatabaseCacheManager::class);
		$cache->expects(self::once())->method('invalidate')->with(FirewallTrustedAutomation::class);

		$rotator = new FirewallAutomationKeyRotator($repo, $cipherV2, $keyringV2, $cache);
		self::assertSame(2, $rotator->rotate());

		self::assertSame('k2', $cipherV2->activeKeyId((string) $legacyAuto->getSecretMaterial()));
		self::assertSame('secret-one', $cipherV2->decryptHmacSecret((string) $legacyAuto->getSecretMaterial(), 'site:7'));
		self::assertSame('k2', $cipherV2->activeKeyId((string) $v1Auto->getSecretMaterial()));
		self::assertSame('secret-two', $cipherV2->decryptHmacSecret((string) $v1Auto->getSecretMaterial(), 'site:7'));
		self::assertSame($alreadyActive, $v2Auto->getSecretMaterial());

		// Site-bound AEAD associated data rejects cross-site ciphertext relocation.
		self::assertNull($cipherV2->decryptHmacSecret((string) $v1Auto->getSecretMaterial(), 'site:99'));
	}

	public function testFirewallAutomationKeyRotatorThrowsWhenCiphertextCannotBeDecrypted(): void
	{
		$keyringV2 = new FirewallAutomationKeyring(['k2' => base64_encode(str_repeat('b', 32))], 'k2');
		$cipherV2 = new FirewallAutomationSecretCipher('legacy-secret', $keyringV2, false);

		$bad = new FirewallTrustedAutomation();
		$bad->setHandle('broken-hook');
		$bad->setAuthMode('hmac');
		$bad->setSiteId(1);
		$bad->setSecretMaterial('v2.'.rtrim(strtr(base64_encode('k1'), '+/', '-_'), '=').'.corrupt');

		$repo = $this->createStub(FirewallTrustedAutomationRepository::class);
		$repo->method('findBy')->willReturn([$bad]);

		$rotator = new FirewallAutomationKeyRotator($repo, $cipherV2, $keyringV2);
		$this->expectException(\UnexpectedValueException::class);
		$rotator->rotate();
	}

	public function testBackgroundQueueRunnerAcquiresAndReleasesLockAndSkipsReleaseOnConflict(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('fetchOne')->willReturn(false);
		$tableNames = new DatabaseTableNameResolver($connection, '');
		$bus = $this->createStub(MessageBusInterface::class);
		$receivers = $this->createStub(ServiceProviderInterface::class);
		$dispatcher = new EventDispatcher();

		// Uncontended lock: acquires once, releases once.
		$acquiredLock = $this->createMock(SharedLockInterface::class);
		$acquiredLock->expects(self::once())->method('acquire')->with(false)->willReturn(true);
		$acquiredLock->expects(self::once())->method('release');
		$uncontendedFactory = $this->createStub(LockFactory::class);
		$uncontendedFactory->method('createLock')->willReturn($acquiredLock);

		$runner = new BackgroundQueueRunner($connection, $tableNames, $bus, $receivers, $dispatcher, lockFactory: $uncontendedFactory);
		self::assertSame(0, $runner->run());

		// Contended lock: returns 0 and never calls release().
		$contendedLock = $this->createMock(SharedLockInterface::class);
		$contendedLock->expects(self::once())->method('acquire')->with(false)->willReturn(false);
		$contendedLock->expects(self::never())->method('release');
		$contendedFactory = $this->createStub(LockFactory::class);
		$contendedFactory->method('createLock')->willReturn($contendedLock);

		$runner2 = new BackgroundQueueRunner($connection, $tableNames, $bus, $receivers, $dispatcher, lockFactory: $contendedFactory);
		self::assertSame(0, $runner2->run());
	}

	public function testDigitalAssetControllerRejectsUnauthorizedBeforeAcquiringLock(): void
	{
		$neverLockFactory = $this->createMock(LockFactory::class);
		$neverLockFactory->expects(self::never())->method('createLock');

		$emptyTokens = new TokenStorage();
		$denyAuth = $this->createStub(AuthorizationCheckerInterface::class);
		$denyAuth->method('isGranted')->willReturn(false);
		$deniedContainer = $this->createStub(ContainerInterface::class);
		$deniedContainer->method('has')->willReturnCallback(static fn (string $id): bool => in_array($id, ['security.token_storage', 'security.authorization_checker'], true));
		$deniedContainer->method('get')->willReturnCallback(static fn (string $id): mixed => match ($id) {
			'security.token_storage' => $emptyTokens,
			'security.authorization_checker' => $denyAuth,
			default => null,
		});
		$securityDenied = $this->createStub(Security::class);
		$accessPolicy = new DigitalAssetAccessPolicy($this->createStub(SiteRepository::class), new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]));
		$versionManager = new DigitalAssetVersionManager(
			$this->createStub(EntityManagerInterface::class),
			$this->createStub(DigitalAssetVersionRepository::class),
			$this->createStub(DigitalAssetVariantRepository::class),
			$accessPolicy,
			$this->createStub(AssetStorageInterface::class),
			$this->createStub(MessageBusInterface::class),
			$this->createStub(EventDispatcherInterface::class),
			new AssetProcessingStateMachine(),
		);

		$assetController = new DigitalAssetController($securityDenied, $deniedContainer);
		$deniedResponse = $assetController->replace(
			5,
			Request::create('/api/admin/assets/5/replace', 'POST'),
			$this->createStub(DigitalAssetRepository::class),
			$accessPolicy,
			$versionManager,
			new DigitalAssetSerializer(),
			$neverLockFactory,
		);
		self::assertSame(Response::HTTP_FORBIDDEN, $deniedResponse->getStatusCode());

		// Authorized replace & rollback acquire post-auth lock, return 409 without release on contention,
		// and release cleanly when acquired.
		$admin = new User();
		$admin->setProperties(new ArrayCollection());
		$admin->setProperty('username', 'admin');
		$admin->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);
		$adminTokens = new TokenStorage();
		$adminTokens->setToken(new UsernamePasswordToken($admin, 'main', ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']));
		$allowAuth = $this->createStub(AuthorizationCheckerInterface::class);
		$allowAuth->method('isGranted')->willReturn(true);
		$adminContainer = $this->createStub(ContainerInterface::class);
		$adminContainer->method('has')->willReturnCallback(static fn (string $id): bool => in_array($id, ['security.token_storage', 'security.authorization_checker'], true));
		$adminContainer->method('get')->willReturnCallback(static fn (string $id): mixed => match ($id) {
			'security.token_storage' => $adminTokens,
			'security.authorization_checker' => $allowAuth,
			default => null,
		});

		$uploadedAsset = new UploadedDigitalAsset('Hero', 'image/png', str_repeat('c', 64));
		$assetRepo = $this->createStub(DigitalAssetRepository::class);
		$assetRepo->method('find')->willReturn($uploadedAsset);

		$tmpFile = tempnam(sys_get_temp_dir(), 'iikiti_lock_test_');
		self::assertNotFalse($tmpFile);
		file_put_contents($tmpFile, 'png-bytes');
		$file = new UploadedFile($tmpFile, 'hero.png', 'image/png', null, true);

		$contendedLock = $this->createMock(SharedLockInterface::class);
		$contendedLock->expects(self::exactly(2))->method('acquire')->with(false)->willReturn(false);
		$contendedLock->expects(self::never())->method('release');
		$contendedFactory = $this->createStub(LockFactory::class);
		$contendedFactory->method('createLock')->willReturn($contendedLock);

		$adminController = new DigitalAssetController($this->createStub(Security::class), $adminContainer);
		try {
			$replaceConflict = $adminController->replace(
				5,
				Request::create('/api/admin/assets/5/replace', 'POST', files: ['file' => $file]),
				$assetRepo,
				$accessPolicy,
				$versionManager,
				new DigitalAssetSerializer(),
				$contendedFactory,
			);
			self::assertSame(Response::HTTP_CONFLICT, $replaceConflict->getStatusCode());

			$rollbackConflict = $adminController->rollbackVersion(
				5,
				1,
				Request::create('/api/admin/assets/5/versions/1/rollback', 'POST', content: '{}'),
				$assetRepo,
				$accessPolicy,
				$versionManager,
				new DigitalAssetSerializer(),
				$contendedFactory,
			);
			self::assertSame(Response::HTTP_CONFLICT, $rollbackConflict->getStatusCode());

			// Uncontended acquire + release even when rollback throws on missing version:
			$acquiredLock = $this->createMock(SharedLockInterface::class);
			$acquiredLock->expects(self::once())->method('acquire')->with(false)->willReturn(true);
			$acquiredLock->expects(self::once())->method('release');
			$acquiredFactory = $this->createStub(LockFactory::class);
			$acquiredFactory->method('createLock')->willReturn($acquiredLock);

			$missingVersionResponse = $adminController->rollbackVersion(
				5,
				99,
				Request::create('/api/admin/assets/5/versions/99/rollback', 'POST', content: '{}'),
				$assetRepo,
				$accessPolicy,
				$versionManager,
				new DigitalAssetSerializer(),
				$acquiredFactory,
			);
			self::assertSame(Response::HTTP_NOT_FOUND, $missingVersionResponse->getStatusCode());
		} finally {
			@unlink($tmpFile);
		}
	}

	public function testExternalAssetStateTokenChangesWhenExternalUriChanges(): void
	{
		$asset = new ExternalDigitalAsset('Doc', 'application/pdf', str_repeat('a', 64));
		$asset->setExternalUri('https://cdn.example.com/a.pdf');
		$asset->setCurrentVersion(1);
		$first = AssetSignedUrlService::stateToken($asset);

		$asset->setExternalUri('https://cdn.example.com/b.pdf');
		$second = AssetSignedUrlService::stateToken($asset);

		self::assertNotSame($first, $second);
	}

	public function testFirewallFeedbackSubscriberPopulatesHashedTokenIdentifierOnPostAuth(): void
	{
		$cache = new ArrayAdapter();
		$rateLimiter = new FirewallRateLimiterManager($cache, new LockFactory(new InMemoryStore()));

		$user = new InMemoryUser('alice', null, ['ROLE_USER']);
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$anomalies = new FirewallAnomalyDetector($cache, new NullLogger());
		$autoBans = new FirewallAutoBanManager(
			$this->createStub(FirewallIpBanRepository::class),
			$this->createStub(EntityManagerInterface::class),
			new FirewallIpRuleStore($this->createStub(FirewallIpRuleRepository::class), $cache, new NullLogger()),
			$cache,
			new NullLogger(),
		);

		$subscriber = new FirewallFeedbackSubscriber(
			$security,
			$rateLimiter,
			$anomalies,
			$autoBans,
			new NullLogger(),
			true,
		);

		$rules = [[
			'id' => 'r1',
			'name' => 'Per-token cap',
			'enabled' => true,
			'algorithm' => 'fixed_window',
			'policy' => 'fixed_window',
			'keyBy' => 'token',
			'limit' => 1,
			'interval' => 60,
			'action' => 'throttle',
			'match' => [
				'routeGroup' => 'api',
				'methods' => [],
				'pathPrefix' => '',
				'pathRegex' => null,
				'authenticated' => 'authenticated',
			],
		]];

		$kernel = $this->createStub(HttpKernelInterface::class);
		foreach (['tok-alpha', 'tok-beta'] as $token) {
			$req = Request::create('/api/items', 'GET', server: ['HTTP_X_AUTH_TOKEN' => $token]);
			$req->attributes->set(FirewallRequestSubscriber::CONTEXT_ATTRIBUTE, [
				'clientIp' => '203.0.113.1',
				'routeGroup' => 'api',
				'policy' => ['rateLimits' => $rules],
			]);
			$event = new RequestEvent($kernel, $req, HttpKernelInterface::MAIN_REQUEST);
			$subscriber->onPostAuthRequest($event);
			self::assertNull($event->getResponse(), sprintf('Distinct token %s should get its own bucket on request 1.', $token));
		}

		// Repeat first token -> exceeds limit 1 because keys are distinct per hashed token.
		$repeat = Request::create('/api/items', 'GET', server: ['HTTP_X_AUTH_TOKEN' => 'tok-alpha']);
		$repeat->attributes->set(FirewallRequestSubscriber::CONTEXT_ATTRIBUTE, [
			'clientIp' => '203.0.113.1',
			'routeGroup' => 'api',
			'policy' => ['rateLimits' => $rules],
		]);
		$repeatEvent = new RequestEvent($kernel, $repeat, HttpKernelInterface::MAIN_REQUEST);
		$subscriber->onPostAuthRequest($repeatEvent);
		self::assertNotNull($repeatEvent->getResponse());
		self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $repeatEvent->getResponse()->getStatusCode());
	}

	public function testDigitalAssetVersionManagerReplaceRejectsAudioViaAssertAudioValidator(): void
	{
		$tmpFile = tempnam(sys_get_temp_dir(), 'iikiti_audio_test_');
		self::assertNotFalse($tmpFile);
		file_put_contents($tmpFile, "RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00D\xac\x00\x00\x88X\x01\x00\x02\x00\x10\x00data\x00\x00\x00\x00");
		$sniffedMime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpFile);
		self::assertIsString($sniffedMime);
		self::assertStringStartsWith('audio/', $sniffedMime);

		$uploaded = new UploadedFile($tmpFile, 'clip.wav', $sniffedMime, null, true);
		$asset = new UploadedDigitalAsset('Clip', $sniffedMime, str_repeat('b', 64));

		$accessPolicy = new DigitalAssetAccessPolicy($this->createStub(SiteRepository::class), new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]));
		$audioProvider = new class($sniffedMime) implements AssetMimeTypeProviderInterface {
			public function __construct(private readonly string $mime)
			{
			}

			/** @return list<AssetMimeTypeDefinition> */
			public function getDefinitions(): array
			{
				return [new AssetMimeTypeDefinition($this->mime, 'wav', 'audio', 1048576, true)];
			}
		};

		$validator = $this->createMock(ValidatorInterface::class);
		$validator->expects(self::once())
			->method('validate')
			->with($uploaded, self::isInstanceOf(Assert\Audio::class))
			->willReturn(new ConstraintViolationList([
				new ConstraintViolation('The file is not a valid audio stream.', null, [], null, '', null),
			]));

		$manager = new DigitalAssetVersionManager(
			$this->createStub(EntityManagerInterface::class),
			$this->createStub(DigitalAssetVersionRepository::class),
			$this->createStub(DigitalAssetVariantRepository::class),
			$accessPolicy,
			$this->createStub(AssetStorageInterface::class),
			$this->createStub(MessageBusInterface::class),
			$this->createStub(EventDispatcherInterface::class),
			new AssetProcessingStateMachine(),
			new AssetMimeTypeRegistry([new CoreAssetMimeTypeProvider(), $audioProvider]),
			validator: $validator,
		);

		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'admin');
		$user->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		try {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage('The file is not a valid audio stream.');
			$manager->replace($asset, $uploaded, $user);
		} finally {
			@unlink($tmpFile);
		}
	}

	public function testPublicDiscoveryProxyEmitsCdnCacheControlAndVaryHeader(): void
	{
		$mockHttp = new MockHttpClient(new MockResponse(
			json_encode(['body' => "User-agent: *\nAllow: /\n", 'contentType' => 'text/plain; charset=UTF-8'], JSON_THROW_ON_ERROR),
			[
				'http_code' => 200,
				'response_headers' => ['content-type' => 'application/json'],
			],
		));
		$api = new BusinessApiClient($mockHttp, 'https://api.example.test', 'test');
		$proxy = new PublicPageApiProxy(
			$api,
			new ApiSessionTokenProvider($api),
			new FiberTaskRunner($mockHttp),
			new GuestApiTokenManager('test-secret'),
		);

		$proxyResponse = $proxy->proxyJsonDocument(
			Request::create('https://example.com/robots.txt'),
			'/api/public/content-optimization/robots',
			'text/plain; charset=UTF-8',
		);
		self::assertSame(Response::HTTP_OK, $proxyResponse->getStatusCode());
		self::assertSame('X-Forwarded-Proto', $proxyResponse->headers->get('Vary'));
		$cdnHeader = (string) $proxyResponse->headers->get('CDN-Cache-Control');
		self::assertStringContainsString('public', $cdnHeader);
		self::assertStringContainsString('max-age=3600', $cdnHeader);
		self::assertStringContainsString('stale-while-revalidate=86400', $cdnHeader);
	}
}
