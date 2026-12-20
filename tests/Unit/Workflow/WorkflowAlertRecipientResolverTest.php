<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Workflow\Notification\WorkflowAlertRecipientResolver;
use iikiti\CMS\Workflow\Notification\WorkflowAlertRecipientTarget;
use PHPUnit\Framework\TestCase;

final class WorkflowAlertRecipientResolverTest extends TestCase
{
	public function testResolvesUsersRolesAndGroupsWithDeduplicationAndCap(): void
	{
		$site = self::createConfiguredStub(Site::class, ['getId' => 7]);

		$u1 = $this->makeUser(1, 'alice@example.com', true, true, ['10']);
		$u2 = $this->makeUser(2, 'bob@example.com', true, true, ['10']);
		$u3 = $this->makeUser(3, 'inactive@example.com', false, true, ['10']);
		$u4 = $this->makeUser(4, 'carol@example.com', true, true, [], [new \iikiti\CMS\Enum\EnumCase('EDITOR', 'ROLE_EDITOR')]);

		$repo = self::createStub(EntityRepository::class);
		$repo->method('findBy')->willReturn([$u1]);
		$repo->method('findAll')->willReturn([$u1, $u2, $u3, $u4]);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);

		$sites = self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class);
		$policy = new SiteAccessPolicy($sites, new \Symfony\Component\Security\Core\Role\RoleHierarchy([]));

		$resolver = new WorkflowAlertRecipientResolver($em, $policy);
		$result = $resolver->resolve($site, [
			WorkflowAlertRecipientTarget::user(1),
			WorkflowAlertRecipientTarget::group(10),
			WorkflowAlertRecipientTarget::role('ROLE_EDITOR'),
		], 2);

		self::assertTrue($result->truncated);
		self::assertSame(3, $result->totalMatched);
		self::assertCount(2, $result->addresses);
		$emails = array_map(static fn ($a): string => $a->getAddress(), $result->addresses);
		self::assertSame(['alice@example.com', 'bob@example.com'], $emails);
		self::assertSame([1, 2], $result->userIds);
	}

	public function testResolvesGroupTargetsViaSqlWithoutCallingFindAll(): void
	{
		$site = self::createConfiguredStub(Site::class, ['getId' => 7]);
		$u2 = $this->makeUser(2, 'bob@example.com', true, true, ['10']);

		$repo = $this->createMock(EntityRepository::class);
		$repo->expects(self::once())->method('findBy')->with(['id' => [2]])->willReturn([$u2]);
		$repo->expects(self::never())->method('findAll');

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);

		$conn = $this->createMock(\Doctrine\DBAL\Connection::class);
		$conn->expects(self::once())->method('fetchFirstColumn')->willReturn([2]);
		$tableNames = new \iikiti\CMS\Doctrine\DatabaseTableNameResolver($conn, 'iikiti_iikiti');

		$sites = self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class);
		$policy = new SiteAccessPolicy($sites, new \Symfony\Component\Security\Core\Role\RoleHierarchy([]));

		$resolver = new WorkflowAlertRecipientResolver($em, $policy, $conn, $tableNames);
		$result = $resolver->resolve($site, [WorkflowAlertRecipientTarget::group(10)]);

		self::assertFalse($result->truncated);
		self::assertSame(1, $result->totalMatched);
		self::assertSame(['bob@example.com'], array_map(static fn ($a): string => $a->getAddress(), $result->addresses));
		self::assertSame([2], $result->userIds);
	}

	/**
	 * @param list<string>                    $groupIds
	 * @param list<\iikiti\CMS\Enum\EnumCase> $siteRoles
	 */
	private function makeUser(int $id, string $email, bool $active, bool $registered, array $groupIds, array $siteRoles = []): User
	{
		$user = self::createStub(User::class);
		$user->method('getId')->willReturn($id);
		$user->method('getEmails')->willReturn([$email]);
		$user->method('getUserIdentifier')->willReturn($email);
		$user->method('getUsername')->willReturn(explode('@', $email)[0]);
		$user->method('isActive')->willReturn($active);
		$user->method('registeredToSite')->willReturn($registered);
		$user->method('getSiteRoles')->willReturn($siteRoles);
		$user->method('getRegistrationRoles')->willReturn($siteRoles);
		$user->method('getGlobalRoles')->willReturn([]);

		$prop = new \iikiti\CMS\Entity\ObjectProperty();
		$prop->setName('groups');
		$prop->setValue($groupIds);
		$props = new \Doctrine\Common\Collections\ArrayCollection(['groups' => $prop]);
		$user->method('getProperties')->willReturn($props);

		return $user;
	}
}
