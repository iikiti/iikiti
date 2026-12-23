<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security\Impersonation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class ImpersonationManagerTest extends TestCase
{
	public function testRejectsNestedImpersonation(): void
	{
		$manager = $this->createManager();
		$actor = $this->makeUser(1, 'superadmin', ['ROLE_SUPER_ADMIN']);
		$target = $this->makeUser(2, 'editor', ['ROLE_EDITOR']);
		$existing = new ImpersonationContext(1, 1, 'superadmin', 3, 'other', new \DateTimeImmutable('+10 minutes'), 'testing');

		$this->expectException(\DomainException::class);
		$this->expectExceptionCode(403);
		$manager->start($actor, $target, 'Nested attempt', 900, 0, null, null, $existing);
	}

	public function testRejectsSelfImpersonation(): void
	{
		$manager = $this->createManager();
		$actor = $this->makeUser(1, 'superadmin', ['ROLE_SUPER_ADMIN']);

		$this->expectException(\InvalidArgumentException::class);
		$manager->start($actor, $actor, 'Self impersonation');
	}

	public function testRejectsNonSuperAdminActor(): void
	{
		$manager = $this->createManager();
		$actor = $this->makeUser(1, 'admin', ['ROLE_ADMIN']);
		$target = $this->makeUser(2, 'editor', ['ROLE_EDITOR']);

		$this->expectException(\DomainException::class);
		$this->expectExceptionCode(403);
		$manager->start($actor, $target, 'Not allowed');
	}

	public function testRejectsDeactivatedTarget(): void
	{
		$manager = $this->createManager();
		$actor = $this->makeUser(1, 'superadmin', ['ROLE_SUPER_ADMIN']);
		$target = $this->makeUser(2, 'deactivated', ['ROLE_EDITOR']);
		$target->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);

		$this->expectException(\DomainException::class);
		$this->expectExceptionCode(409);
		$manager->start($actor, $target, 'Deactivated user');
	}

	public function testRejectsRoleSystemTargetForNonSystemActor(): void
	{
		$manager = $this->createManager();
		$actor = $this->makeUser(1, 'superadmin', ['ROLE_SUPER_ADMIN']);
		$target = $this->makeUser(2, 'system', ['ROLE_SYSTEM']);

		$this->expectException(\DomainException::class);
		$this->expectExceptionCode(403);
		$manager->start($actor, $target, 'Escalation attempt');
	}

	public function testRejectsEmptyReason(): void
	{
		$manager = $this->createManager();
		$actor = $this->makeUser(1, 'superadmin', ['ROLE_SUPER_ADMIN']);
		$target = $this->makeUser(2, 'editor', ['ROLE_EDITOR']);

		$this->expectException(\InvalidArgumentException::class);
		$manager->start($actor, $target, '   ');
	}

	private function createManager(): ImpersonationManager
	{
		$connection = $this->createStub(Connection::class);
		$tableNames = new DatabaseTableNameResolver($connection);
		$em = $this->createStub(EntityManagerInterface::class);
		$userRepo = $this->createStub(UserRepository::class);
		$siteRepo = $this->createStub(SiteRepository::class);
		$siteRepo->method('findAll')->willReturn([]);
		$roleHierarchy = new RoleHierarchy(new DynamicRoleHierarchy()->getMergedHierarchy());
		$siteAccessPolicy = new SiteAccessPolicy($siteRepo, $roleHierarchy);
		$auditRecorder = $this->createStub(AuditRecorder::class);

		return new ImpersonationManager(
			$connection,
			$tableNames,
			$em,
			$userRepo,
			$siteAccessPolicy,
			$roleHierarchy,
			$auditRecorder,
		);
	}

	/**
	 * @param list<string> $globalRoles
	 */
	private function makeUser(int $id, string $username, array $globalRoles): User
	{
		$user = new User();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($user, $id);
		$user->setProperty('username', $username);
		$user->setProperty('roles', [0 => $globalRoles]);

		return $user;
	}
}
