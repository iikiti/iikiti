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
use iikiti\CMS\Security\PermissionChecker;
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
	public function testRejectsMissingOrExpiredTokenWith401(): void
	{
		$controller = $this->controller();
		$tokens = $this->createStub(ApiTokenRepository::class);
		$tokens->method('findOneBy')->willReturn(null);

		$response = $controller->enter(
			Request::create('/api/editor/room/template/5?token=bad'),
			'template',
			5,
			$tokens,
			$this->presenceStore(),
			$this->createStub(PermissionChecker::class),
			new RevisionTargetRegistry([]),
		);

		self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
	}

	public function testRejectsInvalidContextTypeWith400(): void
	{
		$response = $this->controller()->enter(
			Request::create('/api/editor/room/site_home/5?token=ok'),
			'site_home',
			5,
			$this->tokenRepo($this->validToken($this->createStub(User::class))),
			$this->presenceStore(),
			$this->createStub(PermissionChecker::class),
			new RevisionTargetRegistry([]),
		);

		self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
	}

	public function testRejectsUnauthorizedUserWith403(): void
	{
		$checker = $this->createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(false);

		$response = $this->controller()->enter(
			Request::create('/api/editor/room/template/5?token=ok'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->createStub(User::class))),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([]),
		);

		self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
	}

	public function testRejectsTargetUnauthorizedUserWith403(): void
	{
		$checker = $this->createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$provider = $this->providerFor($this->templateWithEpoch(1), false);

		$response = $this->controller()->enter(
			Request::create('/api/editor/room/template/5?token=ok'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->createStub(User::class))),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$provider]),
		);

		self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
	}

	public function testReturns404WhenTargetDoesNotExist(): void
	{
		$checker = $this->createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$provider = $this->createStub(RevisionTargetProviderInterface::class);
		$provider->method('supports')->willReturn(true);
		$provider->method('load')->willReturn(null);

		$response = $this->controller()->enter(
			Request::create('/api/editor/room/template/999?token=ok'),
			'template',
			999,
			$this->tokenRepo($this->validToken($this->createStub(User::class))),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$provider]),
		);

		self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
	}

	public function testReturns409WhenClientEpochIsStaleAndIncludesNotice(): void
	{
		$checker = $this->createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$template = $this->templateWithEpoch(3);
		$provider = $this->providerFor($template);
		$presence = $this->presenceStore();
		$presence->setContentReplaced('template', 5, 3, 12, 'alice');

		$response = $this->controller()->enter(
			Request::create('/api/editor/room/template/5?token=ok&epoch=2'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->createStub(User::class))),
			$presence,
			$checker,
			new RevisionTargetRegistry([$provider]),
		);

		self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true);
		self::assertSame('stale_epoch', $payload['error']);
		self::assertSame(3, $payload['epoch']);
		self::assertSame(12, $payload['contentReplaced']['revisionNumber']);
		self::assertSame('alice', $payload['contentReplaced']['authorLabel']);
	}

	public function testReturnsCurrentEpochRoomChannelOnSuccess(): void
	{
		$checker = $this->createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$template = $this->templateWithEpoch(4);
		$provider = $this->providerFor($template);

		$response = $this->controller()->enter(
			Request::create('/api/editor/room/template/5?token=ok&epoch=4'),
			'template',
			5,
			$this->tokenRepo($this->validToken($this->createStub(User::class))),
			$this->presenceStore(),
			$checker,
			new RevisionTargetRegistry([$provider]),
		);

		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true);
		self::assertSame('room/template:5:4', $payload['room']);
		self::assertSame(4, $payload['epoch']);
		self::assertSame('websocket', $payload['transport']);
	}

	private function controller(): EditorRoomController
	{
		return new EditorRoomController($this->createStub(Security::class), $this->createStub(ContainerInterface::class));
	}

	private function validToken(User $user): ApiToken
	{
		$token = $this->createStub(ApiToken::class);
		$token->method('isExpired')->willReturn(false);
		$token->method('getUser')->willReturn($user);

		return $token;
	}

	private function tokenRepo(?ApiToken $token): ApiTokenRepository
	{
		$repo = $this->createStub(ApiTokenRepository::class);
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
		$provider = $this->createStub(RevisionTargetProviderInterface::class);
		$provider->method('type')->willReturn('template');
		$provider->method('supports')->willReturnCallback(static fn (string $t): bool => 'template' === $t);
		$provider->method('load')->willReturn($template);
		$provider->method('authorize')->willReturn($authorized);

		return $provider;
	}

	private function presenceStore(): PresenceStore
	{
		$values = [];
		$pool = $this->createStub(CacheItemPoolInterface::class);
		$pool->method('getItem')->willReturnCallback(function (string $key) use (&$values): CacheItemInterface {
			return new class($key, $values) implements CacheItemInterface {
				/** @param array<string,mixed> $values */
				public function __construct(private readonly string $key, private array &$values)
				{
				}

				public function getKey(): string { return $this->key; }
				public function get(): mixed { return $this->values[$this->key] ?? null; }
				public function isHit(): bool { return array_key_exists($this->key, $this->values); }
				public function set(mixed $value): static { $this->values[$this->key] = $value; return $this; }
				public function expiresAt(?\DateTimeInterface $expiration): static { return $this; }
				public function expiresAfter(\DateInterval|int|null $time): static { return $this; }
			};
		});
		$pool->method('save')->willReturn(true);

		return new PresenceStore($pool);
	}
}
