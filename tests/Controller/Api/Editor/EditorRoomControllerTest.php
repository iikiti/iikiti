<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Controller\Api\Editor;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Controller\Api\Editor\EditorRoomController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class EditorRoomControllerTest extends TestCase
{
	public function testRejectsQueryTokenAndMissingCredentialsWith401(): void
	{
		$controller = $this->controller(authenticated: false);
		$tokens = self::createStub(ApiTokenRepository::class);
		$tokens->method('findOneBy')->willReturn(null);

		$response = $controller->enter(
			Request::create('/api/editor/room/template/5?token=bad', 'POST'),
			'template',
			5,
			$tokens,
			$this->presenceStore(),
			self::createStub(PermissionChecker::class),
			new RevisionTargetRegistry([]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
	}

	public function testRejectsInvalidContextTypeWith400(): void
	{
		$response = $this->controller()->enter(
			$this->postRequest('/api/editor/room/site_home/5'),
			'site_home',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$this->presenceStore(),
			self::createStub(PermissionChecker::class),
			new RevisionTargetRegistry([]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
	}

	public function testRejectsUnauthorizedUserWith403(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(false);

		$response = $this->controller()->enter(
			$this->postRequest('/api/editor/room/template/5'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
	}

	public function testRejectsTargetUnauthorizedUserWith403(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$provider = $this->providerFor($this->templateWithEpoch(1), false);

		$response = $this->controller()->enter(
			$this->postRequest('/api/editor/room/template/5'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$provider]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
	}

	public function testReturns404WhenTargetDoesNotExist(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$provider = self::createStub(RevisionTargetProviderInterface::class);
		$provider->method('type')->willReturn('template');
		$provider->method('supports')->willReturn(true);
		$provider->method('load')->willReturn(null);

		$response = $this->controller()->enter(
			$this->postRequest('/api/editor/room/template/999'),
			'template',
			999,
			$this->tokenRepo($this->validToken($this->userStub())),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$provider]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
	}

	public function testReturns409OnStaleEpoch(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$provider = $this->providerFor($this->templateWithEpoch(4));
		$presence = $this->presenceStore();
		$presence->setContentReplaced('template', 5, 4, 2, 'editor');

		$response = $this->controller()->enter(
			$this->postRequest('/api/editor/room/template/5', ['epoch' => 2]),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$presence,
			$checker,
			new RevisionTargetRegistry([$provider]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true);
		self::assertSame('stale_epoch', $payload['error']);
		self::assertSame(4, $payload['epoch']);
		self::assertIsArray($payload['contentReplaced'] ?? null);
		self::assertSame('editor', $payload['contentReplaced']['authorLabel'] ?? null);
	}

	public function testRejectsMfaPendingSessionWith401(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$sec = self::createStub(Security::class);
		$sec->method('isGranted')->willReturn(false);
		$mfaGate = new MfaAuthenticationGate($sec, self::createStub(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class));

		$response = $this->controller()->enter(
			$this->postRequest('/api/editor/room/template/5'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$this->providerFor($this->templateWithEpoch(1))]),
			mfaGate: $mfaGate,
		);

		self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
	}

	public function testHeartbeatUpdatesPresenceAndSupportsLocaleAndReusableBlock(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$provider = $this->providerFor($this->templateWithEpoch(4));
		$presence = $this->presenceStore();

		$response = $this->controller()->heartbeat(
			$this->postRequest('/api/editor/room/template/5/heartbeat', ['epoch' => 4, 'blockId' => 'blk_1', 'locale' => 'fr-FR']),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$presence,
			$checker,
			new RevisionTargetRegistry([$provider]),
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true);
		self::assertSame('room/0:template:5:4:fr-FR', $payload['room']);
		self::assertSame(4, $payload['epoch']);
		self::assertCount(1, $payload['presence'] ?? []);

		$stale = $this->controller()->heartbeat(
			$this->postRequest('/api/editor/room/template/5/heartbeat', ['epoch' => 1]),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$presence,
			$checker,
			new RevisionTargetRegistry([$provider]),
			mfaGate: $this->mfaAllowedGate(),
		);
		self::assertSame(Response::HTTP_CONFLICT, $stale->getStatusCode());
	}

	public function testReturnsRoomTicketAndWsUrlOnSuccess(): void
	{
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$template = $this->templateWithEpoch(4);
		$provider = $this->providerFor($template);
		$signer = new CollabTicketSigner('test-secret-0123456789abcdef0123456789');

		$response = $this->controller('wss://collab.example.com')->enter(
			$this->postRequest('/api/editor/room/template/5', ['epoch' => 4]),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->userStub())),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$provider]),
			$signer,
			mfaGate: $this->mfaAllowedGate(),
		);

		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true);
		self::assertSame('room/0:template:5:4', $payload['room']);
		self::assertSame(4, $payload['epoch']);
		self::assertSame('websocket', $payload['transport']);
		self::assertSame('wss://collab.example.com', $payload['wsUrl']);
		self::assertIsString($payload['ticket']);
		self::assertNotNull($signer->verify($payload['ticket']));
	}

	/** @param array<string, mixed> $body */
	private function postRequest(string $uri, array $body = []): Request
	{
		return Request::create($uri, 'POST', [], [], [], ['HTTP_X_AUTH_TOKEN' => 'ok'], [] === $body ? '' : json_encode($body, JSON_THROW_ON_ERROR));
	}

	private function mfaAllowedGate(): MfaAuthenticationGate
	{
		$sec = self::createStub(Security::class);
		$sec->method('isGranted')->willReturn(true);

		return new MfaAuthenticationGate($sec, self::createStub(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class));
	}

	private function controller(?string $wsUrl = null, bool $authenticated = true): EditorRoomController
	{
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($authenticated ? $this->userStub() : null);
		$container = self::createStub(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => 'security.token_storage' === $id);
		$token = self::createStub(\Symfony\Component\Security\Core\Authentication\Token\TokenInterface::class);
		$token->method('getUser')->willReturn($this->userStub());
		$tokenStorage = self::createStub(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class);
		$tokenStorage->method('getToken')->willReturn($authenticated ? $token : null);
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => 'security.token_storage' === $id ? $tokenStorage : null);

		return new EditorRoomController($security, $container, $wsUrl);
	}

	private function userStub(): User
	{
		$user = self::createStub(User::class);
		$user->method('getId')->willReturn(7);
		$user->method('getUsername')->willReturn('editor');

		return $user;
	}

	private function validToken(User $user): ApiToken
	{
		$token = self::createStub(ApiToken::class);
		$token->method('isExpired')->willReturn(false);
		$token->method('getUser')->willReturn($user);

		return $token;
	}

	private function tokenRepo(?ApiToken $token): ApiTokenRepository
	{
		$repo = self::createStub(ApiTokenRepository::class);
		$repo->method('findOneBy')->willReturn($token);

		return $repo;
	}

	private function templateWithEpoch(int $epoch): Template
	{
		$t = new Template();
		(new \ReflectionProperty(DbObject::class, 'properties'))->setValue($t, new ArrayCollection());
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($t, 5);
		$t->setProperty(RoomChannel::EPOCH_PROPERTY, $epoch);

		return $t;
	}

	private function providerFor(Template $template, bool $authorized = true): RevisionTargetProviderInterface
	{
		$provider = self::createStub(RevisionTargetProviderInterface::class);
		$provider->method('type')->willReturn('template');
		$provider->method('supports')->willReturnCallback(static fn (string $t): bool => 'template' === $t);
		$provider->method('load')->willReturn($template);
		$provider->method('authorize')->willReturn($authorized);

		return $provider;
	}

	private function presenceStore(): PresenceStore
	{
		$values = [];
		$pool = self::createStub(CacheItemPoolInterface::class);
		$pool->method('getItem')->willReturnCallback(function (string $key) use (&$values): CacheItemInterface {
			return new class($key, $values) implements CacheItemInterface {
				/** @param array<string,mixed> $values */
				public function __construct(private readonly string $key, private array &$values)
				{
				}

				public function getKey(): string
				{
					return $this->key;
				}

				public function get(): mixed
				{
					return $this->values[$this->key] ?? null;
				}

				public function isHit(): bool
				{
					return array_key_exists($this->key, $this->values);
				}

				public function set(mixed $value): static
				{
					$this->values[$this->key] = $value;

					return $this;
				}

				public function expiresAt(?\DateTimeInterface $expiration): static
				{
					return $this;
				}

				public function expiresAfter(\DateInterval|int|null $time): static
				{
					return $this;
				}
			};
		});
		$pool->method('save')->willReturn(true);

		return new PresenceStore($pool);
	}
}
