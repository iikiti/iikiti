<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SectionAccessEvaluatorBatchTest extends TestCase
{
	private function makeSiteAccessPolicy(): SiteAccessPolicy
	{
		return new SiteAccessPolicy(
			$this->createStub(SiteRepository::class),
			new RoleHierarchy([]),
		);
	}

	public function testEvaluateFolderModesReturnsEmptyArrayForEmptyInput(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('fetchAllAssociative');

		$evaluator = new SectionAccessEvaluator(
			$connection,
			new DatabaseTableNameResolver($connection, 'public'),
			$this->createStub(UserGroupMembershipService::class),
			$this->makeSiteAccessPolicy(),
		);

		self::assertSame([], $evaluator->evaluateFolderModes(null, [], new Site()));
	}

	public function testEvaluateFolderModesBatchesForAnonymousViewer(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $v): string => '"'.$v.'"');
		$connection->expects(self::once())
			->method('fetchAllAssociative')
			->willReturn([
				['object_id' => 10, 'effective_mode' => 'public'],
				['object_id' => 20, 'effective_mode' => 'authenticated'],
				['object_id' => 30, 'effective_mode' => 'restricted'],
				['object_id' => 40, 'effective_mode' => 'inherit'],
			]);

		$evaluator = new SectionAccessEvaluator(
			$connection,
			new DatabaseTableNameResolver($connection, 'public'),
			$this->createStub(UserGroupMembershipService::class),
			$this->makeSiteAccessPolicy(),
		);

		$result = $evaluator->evaluateFolderModes(null, [10, 20, 30, 40, 50], new Site());

		self::assertSame(SectionAccessDecision::ALLOW, $result[10]);
		self::assertSame(SectionAccessDecision::REQUIRE_LOGIN, $result[20]);
		self::assertSame(SectionAccessDecision::REQUIRE_LOGIN, $result[30]);
		self::assertSame(SectionAccessDecision::ALLOW, $result[40]);
		self::assertSame(SectionAccessDecision::ALLOW, $result[50]);
	}

	public function testEvaluateFolderModesBatchesGroupsForAuthenticatedViewer(): void
	{
		$user = new User();
		$ref = new \ReflectionProperty($user, 'id');
		$ref->setValue($user, 99);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $v): string => '"'.$v.'"');
		$connection->expects(self::exactly(2))
			->method('fetchAllAssociative')
			->willReturnOnConsecutiveCalls(
				[
					['object_id' => 10, 'effective_mode' => 'restricted'],
					['object_id' => 20, 'effective_mode' => 'restricted'],
					['object_id' => 30, 'effective_mode' => 'authenticated'],
				],
				[
					['object_id' => 10, 'group_id' => 5],
					['object_id' => 20, 'group_id' => 8],
				],
			);

		$memberships = $this->createMock(UserGroupMembershipService::class);
		$memberships->expects(self::once())->method('getEffectiveGroupIdsForUser')->with(99)->willReturn([5]);

		$evaluator = new SectionAccessEvaluator(
			$connection,
			new DatabaseTableNameResolver($connection, 'public'),
			$memberships,
			$this->makeSiteAccessPolicy(),
		);
		$result = $evaluator->evaluateFolderModes($user, [10, 20, 30], new Site());

		self::assertSame(SectionAccessDecision::ALLOW, $result[10]);
		self::assertSame(SectionAccessDecision::DENY_FORBIDDEN, $result[20]);
		self::assertSame(SectionAccessDecision::ALLOW, $result[30]);
	}
}
