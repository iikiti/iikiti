<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Event\UserDeactivatedEvent;
use iikiti\CMS\Security\ApiTokenManager;
use iikiti\CMS\Security\UserDeactivationService;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class UserDeactivationServiceTest extends TestCase
{
	public function testDeactivateSetsStatusBumpsVersionRevokesTokensAndAudits(): void
	{
		$user = $this->makeUser(10, 'alice', [0 => ['ROLE_EDITOR']]);

		$conn = self::createStub(Connection::class);
		$conn->method('isTransactionActive')->willReturn(false);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($conn);
		$em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $cb) => $cb($em));
		$em->expects(self::once())->method('flush');

		$tableNames = new DatabaseTableNameResolver($conn);
		$tokens = $this->createMock(ApiTokenManager::class);
		$tokens->expects(self::once())->method('revokeForUser')->with($user, 'deactivation');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record')->with(
			self::stringContains('alice'),
			'user_deactivated',
			'User',
			10,
		);

		$dispatcher = $this->createMock(EventDispatcherInterface::class);
		$dispatcher->expects(self::once())->method('dispatch')->with(self::isInstanceOf(UserDeactivatedEvent::class));

		$service = new UserDeactivationService($em, $tableNames, $tokens, $audit, $dispatcher);
		$service->deactivate($user, 'scim:1', null, 'system');

		self::assertFalse($user->isActive());
		self::assertSame(User::ACCOUNT_STATUS_DEACTIVATED, $user->getAccountStatus());
		self::assertSame('scim:1', $user->getDeactivationSource());
		self::assertNotNull($user->getDeactivatedAt());
		self::assertSame(1, $user->getCredentialsVersion());
	}

	public function testDeactivateRefusesLastActiveSuperAdmin(): void
	{
		$admin = $this->makeUser(1, 'root', [0 => ['ROLE_SUPER_ADMIN']]);

		$conn = self::createStub(Connection::class);
		$conn->method('isTransactionActive')->willReturn(false);
		$conn->method('fetchOne')->willReturn(false); // no other active super admin

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($conn);
		$em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $cb) => $cb($em));
		$em->expects(self::never())->method('flush');

		$tableNames = new DatabaseTableNameResolver($conn);

		$service = new UserDeactivationService(
			$em,
			$tableNames,
			self::createStub(ApiTokenManager::class),
			self::createStub(AuditRecorder::class),
			self::createStub(EventDispatcherInterface::class),
		);

		$this->expectException(\DomainException::class);
		$service->deactivate($admin, 'admin');
	}

	public function testReactivateRestoresActiveStatusAndAudits(): void
	{
		$user = $this->makeUser(12, 'carol', [0 => ['ROLE_USER']]);
		$user->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);
		$user->setDeactivationSource('scim:1');

		$conn = self::createStub(Connection::class);
		$conn->method('isTransactionActive')->willReturn(false);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($conn);
		$em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $cb) => $cb($em));
		$em->expects(self::once())->method('flush');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record')->with(
			self::stringContains('carol'),
			'user_reactivated',
			'User',
			12,
		);

		$service = new UserDeactivationService(
			$em,
			new DatabaseTableNameResolver($conn),
			self::createStub(ApiTokenManager::class),
			$audit,
			self::createStub(EventDispatcherInterface::class),
		);
		$service->reactivate($user, 'admin');

		self::assertTrue($user->isActive());
		self::assertNull($user->getDeactivationSource());
	}

	public function testRevokeSessionsBumpsVersionAndRevokesTokensWithoutDeactivating(): void
	{
		$user = $this->makeUser(11, 'bob', [0 => ['ROLE_USER']]);

		$conn = self::createStub(Connection::class);
		$conn->method('isTransactionActive')->willReturn(false);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($conn);
		$em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $cb) => $cb($em));
		$em->expects(self::once())->method('flush');

		$tokens = $this->createMock(ApiTokenManager::class);
		$tokens->expects(self::once())->method('revokeForUser')->with($user, 'role_reduction');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record')->with(
			self::stringContains('bob'),
			'user_sessions_revoked',
			'User',
			11,
		);

		$service = new UserDeactivationService(
			$em,
			new DatabaseTableNameResolver($conn),
			$tokens,
			$audit,
			self::createStub(EventDispatcherInterface::class),
		);
		$service->revokeSessions($user, 'role_reduction', 3, 'system');

		self::assertTrue($user->isActive());
		self::assertSame(1, $user->getCredentialsVersion());
	}

	/**
	 * @param array<int, list<string>> $roles
	 */
	private function makeUser(int $id, string $username, array $roles): User
	{
		$user = new User();
		$ref = new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id');
		$ref->setValue($user, $id);

		$uProp = new ObjectProperty();
		$uProp->setName('username');
		$uProp->setValue($username);
		$uProp->setObject($user);
		$user->getProperties()->set('username', $uProp);

		$rProp = new ObjectProperty();
		$rProp->setName('roles');
		$rProp->setValue($roles);
		$rProp->setObject($user);
		$user->getProperties()->set('roles', $rProp);

		return $user;
	}
}
