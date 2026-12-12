<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Security\UserDeactivationService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SUPER_ADMIN')]
#[Route('/api/admin/users/{id}', requirements: ['id' => '\d+'])]
final readonly class UserLifecycleAdminController
{
	public function __construct(
		private UserRepository $users,
		private UserDeactivationService $deactivationService,
		private SudoModeGuard $sudoModeGuard,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private RoleHierarchyInterface $roleHierarchy,
	) {
	}

	#[Route('/deactivate', name: 'api_admin_user_deactivate', methods: ['POST'])]
	public function deactivate(int $id): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireGlobalSuperAdmin();
		$user = $this->findUserOr404($id);
		$this->assertCanMutateTarget($actor, $user);

		try {
			$this->deactivationService->deactivate($user, 'admin');
		} catch (\DomainException $e) {
			throw new ConflictHttpException($e->getMessage(), $e);
		}

		return new JsonResponse([
			'id' => $user->getId(),
			'accountStatus' => $user->getAccountStatus(),
			'deactivatedAt' => $user->getDeactivatedAt()?->format(\DateTimeInterface::ATOM),
			'deactivationSource' => $user->getDeactivationSource(),
			'credentialsVersion' => $user->getCredentialsVersion(),
		], Response::HTTP_OK);
	}

	#[Route('/reactivate', name: 'api_admin_user_reactivate', methods: ['POST'])]
	public function reactivate(int $id): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireGlobalSuperAdmin();
		$user = $this->findUserOr404($id);
		$this->assertCanMutateTarget($actor, $user);

		$this->deactivationService->reactivate($user, 'admin');

		return new JsonResponse([
			'id' => $user->getId(),
			'accountStatus' => $user->getAccountStatus(),
			'credentialsVersion' => $user->getCredentialsVersion(),
		], Response::HTTP_OK);
	}

	#[Route('/revoke-sessions', name: 'api_admin_user_revoke_sessions', methods: ['POST'])]
	public function revokeSessions(int $id): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireGlobalSuperAdmin();
		$user = $this->findUserOr404($id);
		$this->assertCanMutateTarget($actor, $user);

		$this->deactivationService->revokeSessions($user, 'admin_revoke');

		return new JsonResponse([
			'id' => $user->getId(),
			'accountStatus' => $user->getAccountStatus(),
			'credentialsVersion' => $user->getCredentialsVersion(),
		], Response::HTTP_OK);
	}

	private function requireGlobalSuperAdmin(): User
	{
		$actor = $this->security->getUser();
		if (!$actor instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($actor)) {
			throw new AccessDeniedHttpException('Global ROLE_SUPER_ADMIN privileges are required for user lifecycle actions.');
		}

		$globalRoles = $this->getGlobalRoles($actor);
		if (!\in_array('ROLE_SUPER_ADMIN', $this->roleHierarchy->getReachableRoleNames($globalRoles), true)) {
			throw new AccessDeniedHttpException('Global ROLE_SUPER_ADMIN privileges are required for user lifecycle actions.');
		}

		return $actor;
	}

	private function assertCanMutateTarget(User $actor, User $target): void
	{
		$targetGlobal = $this->getGlobalRoles($target);
		if (\in_array('ROLE_SYSTEM', $targetGlobal, true)) {
			$actorReachable = $this->roleHierarchy->getReachableRoleNames($this->getGlobalRoles($actor));
			if (!\in_array('ROLE_SYSTEM', $actorReachable, true)) {
				throw new AccessDeniedHttpException('Only ROLE_SYSTEM may modify a ROLE_SYSTEM account.');
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function getGlobalRoles(User $user): array
	{
		$rolesValue = $user->getProperties()->get('roles')?->getValue();

		return \is_array($rolesValue) && \is_array($rolesValue[0] ?? null) ?
			array_values(array_filter($rolesValue[0], 'is_string')) :
			[];
	}

	private function findUserOr404(int $id): User
	{
		$user = $this->users->find($id);
		if (!$user instanceof User) {
			throw new NotFoundHttpException(sprintf('User #%d not found.', $id));
		}

		return $user;
	}
}
