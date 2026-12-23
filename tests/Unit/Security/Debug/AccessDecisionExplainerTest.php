<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security\Debug;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Repository\RoleRepository;
use iikiti\CMS\Security\Debug\AccessDecisionExplainer;
use iikiti\CMS\Security\Debug\ExplainAccessRequest;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Security\SectionAccessManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class AccessDecisionExplainerTest extends TestCase
{
	public function testDeactivatedUserIsDeniedInAccountStatusStep(): void
	{
		$viewer = new User();
		$this->assignId($viewer, 1);
		$viewer->setProperty('username', 'superadmin');
		$viewer->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		$deactivated = new User();
		$this->assignId($deactivated, 5);
		$deactivated->setProperty('username', 'former_editor');
		$deactivated->setProperty('roles', [0 => ['ROLE_EDITOR']]);
		$deactivated->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);

		$explainer = $this->createExplainer($deactivated);
		$result = $explainer->explain($viewer, new ExplainAccessRequest(
			userId: 5,
			siteId: 0,
			objectType: 'Page',
			action: 'write',
		));

		self::assertSame('deny', $result['verdict']);
		self::assertCount(9, $result['steps']);
		self::assertSame('account_status', $result['steps'][0]['id']);
		self::assertSame('deny', $result['steps'][0]['status']);
	}

	public function testMfaPendingAndVotersTraceAllNineSteps(): void
	{
		$viewer = new User();
		$this->assignId($viewer, 1);
		$viewer->setProperty('username', 'superadmin');
		$viewer->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		$editor = new User();
		$this->assignId($editor, 6);
		$editor->setProperty('username', 'active_editor');
		$editor->setProperty('roles', [0 => ['ROLE_EDITOR']]);

		$denyVoter = new class implements VoterInterface {
			public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
			{
				$vote?->addReason('MFA required');

				return self::ACCESS_DENIED;
			}
		};

		$explainer = $this->createExplainer($editor, [$denyVoter]);
		$result = $explainer->explain($viewer, new ExplainAccessRequest(
			userId: 6,
			siteId: 0,
			objectType: 'Page',
			action: 'write',
			voterAttribute: 'ROLE_EDITOR',
			simulatedAuthState: ExplainAccessRequest::AUTH_MFA_PENDING,
		));

		self::assertSame('deny', $result['verdict']);
		self::assertCount(9, $result['steps']);
		self::assertSame('deny', $result['steps'][1]['status']);
		self::assertSame('DENIED', $result['steps'][8]['details']['voters'][0]['vote']);
		self::assertSame(['MFA required'], $result['steps'][8]['details']['voters'][0]['reasons']);
	}

	/**
	 * @param list<VoterInterface> $voters
	 */
	private function createExplainer(User $targetUser, array $voters = []): AccessDecisionExplainer
	{
		$editorRole = new Role('Editor', 'ROLE_EDITOR', ['page' => ['read', 'write']]);
		$roleRepo = $this->createStub(RoleRepository::class);
		$roleRepo->method('findBy')->willReturn([$editorRole]);

		$userRepo = $this->createStub(UserRepository::class);
		$userRepo->method('find')->willReturn($targetUser);

		$groupRepo = $this->createStub(UserGroupRepository::class);
		$groupRepo->method('findBy')->willReturn([]);

		$site = new Site();
		$this->assignId($site, 1);
		$siteRepo = $this->createStub(SiteRepository::class);
		$siteRepo->method('find')->willReturn($site);
		$siteRepo->method('findAll')->willReturn([$site]);

		$dynamicHierarchy = new DynamicRoleHierarchy();
		$roleHierarchy = new RoleHierarchy($dynamicHierarchy->getMergedHierarchy());

		$membershipService = $this->createStub(UserGroupMembershipService::class);
		$membershipService->method('getMembershipsWithSourcesForUser')->willReturn([]);

		$em = $this->createStub(EntityManagerInterface::class);
		$permissionChecker = new PermissionChecker($roleRepo, $em, $roleHierarchy, $membershipService);
		$siteAccessPolicy = new SiteAccessPolicy($siteRepo, $roleHierarchy);

		$sectionManager = $this->createStub(SectionAccessManager::class);
		$sectionEvaluator = $this->createStub(SectionAccessEvaluator::class);
		$sectionEvaluator->method('evaluateSiteDefault')->willReturn(SectionAccessDecision::ALLOW);

		$connection = $this->createStub(Connection::class);
		$connection->method('fetchAllAssociative')->willReturn([]);
		$lockManager = new EditorLockManager($connection, new DatabaseTableNameResolver($connection));
		$lockPolicy = new EditorLockAccessPolicy($permissionChecker, $siteAccessPolicy);

		return new AccessDecisionExplainer(
			$permissionChecker,
			$roleRepo,
			$roleHierarchy,
			$dynamicHierarchy,
			$groupRepo,
			$userRepo,
			$membershipService,
			$siteRepo,
			$siteAccessPolicy,
			$sectionManager,
			$sectionEvaluator,
			$lockManager,
			$lockPolicy,
			$em,
			$voters,
		);
	}

	private function assignId(DbObject $entity, int $id): void
	{
		new \ReflectionProperty(DbObject::class, 'id')->setValue($entity, $id);
	}
}
