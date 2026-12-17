<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\UserLastLoginSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class UserLastLoginSubscriberTest extends TestCase
{
	public function testRecordsLastLoginOnMainFirewallAndInsertsWhenMissing(): void
	{
		$conn = $this->createMock(Connection::class);
		$calls = [];
		$conn->expects(self::exactly(2))->
			method('executeStatement')->
			willReturnCallback(static function (string $sql, array $params) use (&$calls): int {
				$calls[] = ['sql' => $sql, 'params' => $params];

				return 1 === count($calls) ? 0 : 1;
			});

		$resolver = new DatabaseTableNameResolver($conn, 'public');
		$subscriber = new UserLastLoginSubscriber($conn, $resolver, new NullLogger());

		$user = new User();
		$ref = new \ReflectionProperty($user, 'id');
		$ref->setValue($user, 42);

		$event = new LoginSuccessEvent(
			$this->createStub(AuthenticatorInterface::class),
			new SelfValidatingPassport(new UserBadge('alice', static fn (): User => $user)),
			$this->createStub(TokenInterface::class),
			Request::create('/login', 'POST'),
			null,
			'main',
		);

		$subscriber->onLoginSuccess($event);

		self::assertCount(2, $calls);
		self::assertStringContainsString('UPDATE', $calls[0]['sql']);
		self::assertStringContainsString('INSERT INTO', $calls[1]['sql']);
		// Must not attach an unmanaged ObjectProperty to the managed User entity.
		self::assertNull($user->getLastLoginAt());
	}

	public function testIgnoresNonMainFirewalls(): void
	{
		$conn = $this->createMock(Connection::class);
		$conn->expects(self::never())->method('executeStatement');

		$resolver = new DatabaseTableNameResolver($conn, 'public');
		$subscriber = new UserLastLoginSubscriber($conn, $resolver, new NullLogger());

		$user = new User();
		$event = new LoginSuccessEvent(
			$this->createStub(AuthenticatorInterface::class),
			new SelfValidatingPassport(new UserBadge('alice', static fn (): User => $user)),
			$this->createStub(TokenInterface::class),
			Request::create('/api/users', 'GET'),
			null,
			'api',
		);

		$subscriber->onLoginSuccess($event);
		self::assertNull($user->getLastLoginAt());
	}
}
