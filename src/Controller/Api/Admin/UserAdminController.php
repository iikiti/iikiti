<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * End-to-end Admin & MCP API for User CRUD and per-site role assignments.
 */
#[Route('/api/admin/users', name: 'api_admin_users_')]
final class UserAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly UserRepository $userRepository,
		private readonly SiteRepository $siteRepository,
		private readonly UserPasswordHasherInterface $passwordHasher,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SudoModeGuard $sudoModeGuard,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	#[Route('', name: 'create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$actor = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('users:write');

		$data = $request->toArray();
		$username = trim((string) ($data['username'] ?? ''));
		$password = (string) ($data['password'] ?? '');
		if ('' === $username || mb_strlen($username) > 120) {
			return $this->json(['error' => 'Username must be between 1 and 120 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if (strlen($password) < 12) {
			return $this->json(['error' => 'Password must be at least 12 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$emails = $this->normalizeEmails($data['emails'] ?? ($data['email'] ?? []));
		if ([] === $emails) {
			return $this->json(['error' => 'At least one valid email address is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		if ([] !== $this->userRepository->findByProperty('username', $username)) {
			return $this->json(['error' => sprintf('Username "%s" already exists.', $username)], Response::HTTP_CONFLICT);
		}

		$rolesMap = [];
		$globalRoles = $this->normalizeRoles($data['globalRoles'] ?? []);
		if ([] !== $globalRoles) {
			$rolesMap[0] = $globalRoles;
		}
		if (isset($data['siteAssignments']) && is_array($data['siteAssignments'])) {
			foreach ($data['siteAssignments'] as $assignment) {
				if (!is_array($assignment) || !isset($assignment['siteId']) || !is_numeric($assignment['siteId'])) {
					continue;
				}
				$siteId = (int) $assignment['siteId'];
				if ($siteId <= 0 || !$this->siteRepository->find($siteId) instanceof Site) {
					return $this->json(['error' => sprintf('Site #%d not found.', $siteId)], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
				$siteRoles = $this->normalizeRoles($assignment['roles'] ?? ['ROLE_MEMBER']);
				$rolesMap[$siteId] = [] !== $siteRoles ? $siteRoles : ['ROLE_MEMBER'];
			}
		}

		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setSiteId(0);
		$user->setCreatorId((int) ($actor->getId() ?? 0));
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperty('username', $username);
		$user->setProperty('emails', $emails);
		$user->setProperty('password', $this->passwordHasher->hashPassword($user, $password));
		$user->setProperty('roles', $rolesMap);
		$user->setAccountStatus(User::ACCOUNT_STATUS_ACTIVE);

		$this->entityManager->persist($user);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Created user "%s"', $username),
			'created',
			'user',
			$user->getId(),
			details: ['emails' => $emails, 'siteIds' => array_keys($rolesMap)],
		);

		try {
			$this->pipelineDispatcher?->dispatch(0, 'core.user.created', [
				'user' => ['id' => $user->getId(), 'username' => $username],
				'email' => $emails[0],
			]);
		} catch (\Throwable) {
			// Do not fail user creation if async pipeline dispatch fails.
		}

		return $this->json($this->serializeUser($user), Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$actor = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('users:write');

		$user = $this->findUserOrFail($id);
		$data = $request->toArray();

		if (array_key_exists('emails', $data) || array_key_exists('email', $data)) {
			$emails = $this->normalizeEmails($data['emails'] ?? $data['email']);
			if ([] === $emails) {
				return $this->json(['error' => 'At least one valid email address is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$user->setProperty('emails', $emails);
		}
		if (isset($data['password']) && is_string($data['password']) && '' !== $data['password']) {
			if (strlen($data['password']) < 12) {
				return $this->json(['error' => 'Password must be at least 12 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$user->setProperty('password', $this->passwordHasher->hashPassword($user, $data['password']));
			$user->incrementCredentialsVersion();
		}
		if (array_key_exists('globalRoles', $data)) {
			$rolesMap = $this->readRolesMap($user);
			$rolesMap[0] = $this->normalizeRoles($data['globalRoles']);
			$user->setProperty('roles', $rolesMap);
		}
		if (isset($data['accountStatus']) && is_string($data['accountStatus'])) {
			try {
				$user->setAccountStatus($data['accountStatus']);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Updated user #%d ("%s")', $id, $user->getUsername() ?? ''),
			'updated',
			'user',
			$id,
		);

		return $this->json($this->serializeUser($user));
	}

	#[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$actor = $this->requireUser();
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('users:delete');

		if ((int) $actor->getId() === $id) {
			return $this->json(['error' => 'You cannot delete your own account.'], Response::HTTP_CONFLICT);
		}

		$user = $this->findUserOrFail($id);
		$username = $user->getUsername() ?? '';
		$this->entityManager->remove($user);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Deleted user #%d ("%s")', $id, $username),
			'deleted',
			'user',
			$id,
		);

		return $this->json(['deleted' => true, 'id' => $id]);
	}

	#[Route('/{id}/sites', name: 'sites_list', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function listSites(int $id): JsonResponse
	{
		$actor = $this->requireUser();
		$user = $this->findUserOrFail($id);
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor) && (int) $actor->getId() !== $id) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$rolesMap = $this->readRolesMap($user);
		$globalRoles = $rolesMap[0] ?? [];
		$sites = [];
		foreach ($rolesMap as $siteId => $roles) {
			if (0 === $siteId) {
				continue;
			}
			$sites[] = ['siteId' => $siteId, 'roles' => $roles];
		}

		return $this->json([
			'userId' => $id,
			'globalRoles' => $globalRoles,
			'sites' => $sites,
		]);
	}

	#[Route('/{id}/sites/{siteId}', name: 'sites_assign', requirements: ['id' => '\d+', 'siteId' => '\d+'], methods: ['PUT'])]
	public function assignSite(int $id, int $siteId, Request $request): JsonResponse
	{
		$actor = $this->requireUser();
		$site = $this->siteRepository->find($siteId);
		if (!$site instanceof Site) {
			throw $this->createNotFoundException(sprintf('Site #%d not found.', $siteId));
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor) && !$this->siteAccessPolicy->canManageSite($actor, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('users:site_assign');

		$user = $this->findUserOrFail($id);
		$data = $request->toArray();
		$roles = $this->normalizeRoles($data['roles'] ?? ['ROLE_MEMBER']);
		if ([] === $roles) {
			$roles = ['ROLE_MEMBER'];
		}

		$rolesMap = $this->readRolesMap($user);
		$rolesMap[$siteId] = $roles;
		$user->setProperty('roles', $rolesMap);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Assigned user #%d to site #%d', $id, $siteId),
			'assigned_role',
			'user',
			$id,
			details: ['roles' => $roles],
			siteId: $siteId,
		);

		return $this->json(['userId' => $id, 'siteId' => $siteId, 'roles' => $roles]);
	}

	#[Route('/{id}/sites/{siteId}', name: 'sites_unassign', requirements: ['id' => '\d+', 'siteId' => '\d+'], methods: ['DELETE'])]
	public function unassignSite(int $id, int $siteId): JsonResponse
	{
		$actor = $this->requireUser();
		$site = $this->siteRepository->find($siteId);
		if (!$site instanceof Site) {
			throw $this->createNotFoundException(sprintf('Site #%d not found.', $siteId));
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor) && !$this->siteAccessPolicy->canManageSite($actor, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		$this->sudoModeGuard->requireRecentAuthentication('users:site_assign');

		$user = $this->findUserOrFail($id);
		$rolesMap = $this->readRolesMap($user);
		unset($rolesMap[$siteId]);
		$user->setProperty('roles', $rolesMap);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Removed user #%d from site #%d', $id, $siteId),
			'removed_role',
			'user',
			$id,
			siteId: $siteId,
		);

		return $this->json(['userId' => $id, 'siteId' => $siteId, 'removed' => true]);
	}

	private function requireUser(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			throw $this->createAccessDeniedException('Authentication required.');
		}

		return $user;
	}

	private function findUserOrFail(int $id): User
	{
		$user = $this->userRepository->find($id);
		if (!$user instanceof User) {
			throw $this->createNotFoundException(sprintf('User #%d not found.', $id));
		}

		return $user;
	}

	/** @return list<string> */
	private function normalizeEmails(mixed $raw): array
	{
		$list = is_string($raw) ? [$raw] : (is_array($raw) ? $raw : []);
		$valid = [];
		foreach ($list as $email) {
			if (is_string($email)) {
				$trimmed = strtolower(trim($email));
				if (false !== filter_var($trimmed, \FILTER_VALIDATE_EMAIL)) {
					$valid[] = $trimmed;
				}
			}
		}

		return array_values(array_unique($valid));
	}

	/** @return list<string> */
	private function normalizeRoles(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$roles = [];
		foreach ($raw as $role) {
			if (is_string($role) && '' !== trim($role)) {
				$roles[] = strtoupper(trim($role));
			}
		}

		return array_values(array_unique($roles));
	}

	/** @return array<int, list<string>> */
	private function readRolesMap(User $user): array
	{
		$raw = $user->getProperties()->get('roles')?->getValue();
		if (!is_array($raw)) {
			return [];
		}
		$map = [];
		foreach ($raw as $siteId => $roles) {
			$map[(int) $siteId] = $this->normalizeRoles($roles);
		}

		return $map;
	}

	/** @return array<string, mixed> */
	private function serializeUser(User $user): array
	{
		$rolesMap = $this->readRolesMap($user);
		$globalRoles = $rolesMap[0] ?? [];
		$siteAssignments = [];
		foreach ($rolesMap as $siteId => $roles) {
			if (0 === $siteId) {
				continue;
			}
			$siteAssignments[] = ['siteId' => $siteId, 'roles' => $roles];
		}

		return [
			'id' => $user->getId(),
			'uuid' => $user->getUuid(),
			'username' => $user->getUsername(),
			'emails' => $user->getEmails() ?? [],
			'accountStatus' => $user->getAccountStatus(),
			'globalRoles' => $globalRoles,
			'siteAssignments' => $siteAssignments,
		];
	}
}
