<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\UserGroupResource;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Handles CRUD operations on user groups for the admin UI.
 *
 * Enforces:
 * - System-locked protection (system groups cannot be deleted).
 * - Site-scoping: site managers/admins manage groups for their site only;
 *   global admins manage global (`site_id = 0`) and any site's groups.
 * - ACL privilege-escalation protection: editing `UserGroup.permissions` is
 *   restricted strictly to global admins (`ROLE_SUPER_ADMIN` / `ROLE_SYSTEM`).
 *
 * @implements ProcessorInterface<UserGroupResource|int, mixed>
 */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class UserGroupProcessor implements ProcessorInterface
{
	public function __construct(
		private UserGroupRepository $userGroupRepository,
		private EntityManagerInterface $entityManager,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?Security $security = null,
	) {
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		return match ($operation->getName()) {
			'admin_user_group_create' => $data instanceof UserGroupResource ?
				$this->create($data) :
				throw new BadRequestHttpException('Invalid user group payload.'),
			'admin_user_group_update' => $data instanceof UserGroupResource ?
				$this->update($data, $uriVariables['id'] ?? null) :
				throw new BadRequestHttpException('Invalid user group payload.'),
			'admin_user_group_delete' => $this->delete($uriVariables['id'] ?? null),
			default => $data,
		};
	}

	private function create(UserGroupResource $resource): UserGroupResource
	{
		$isGlobalAdmin = $this->isCurrentUserGlobalAdmin();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		$targetSiteId = $isGlobalAdmin ? max(0, $resource->siteId) : $currentSiteId;
		if (!$isGlobalAdmin && $targetSiteId <= 0) {
			throw new AccessDeniedHttpException('Only global administrators can create global user groups.');
		}
		if (!$isGlobalAdmin && [] !== $resource->permissions) {
			throw new AccessDeniedHttpException('Only global administrators can assign ACL permissions to user groups.');
		}

		$group = new UserGroup();
		$group->setSiteId($targetSiteId);
		$group->setName($resource->name);
		$group->setLabel($resource->label);
		$group->setDescription($resource->description);
		$group->setSystem(false);
		$group->setPermissions($isGlobalAdmin ? $resource->permissions : []);

		$this->entityManager->persist($group);
		$this->entityManager->flush();

		return UserGroupResource::fromEntity($group, 0);
	}

	private function update(UserGroupResource $resource, int|string|null $id): UserGroupResource
	{
		if (null === $id) {
			throw new NotFoundHttpException('User group not found.');
		}
		$group = $this->userGroupRepository->find($id, null, null, ['filterBySite' => false]);
		if (!$group instanceof UserGroup) {
			throw new NotFoundHttpException(sprintf('User group %d not found.', $id));
		}

		$isGlobalAdmin = $this->isCurrentUserGlobalAdmin();
		$this->assertCanMutateGroup($group, $isGlobalAdmin);

		$group->setName($resource->name);
		$group->setLabel($resource->label);
		$group->setDescription($resource->description);
		if (!$group->isSystem()) {
			$group->setHidden($resource->isHidden);
			if ($resource->permissions !== $group->getPermissions()) {
				if (!$isGlobalAdmin) {
					throw new AccessDeniedHttpException('Only global administrators can modify user group ACL permissions.');
				}
				$group->setPermissions($resource->permissions);
			}
		}

		$this->entityManager->persist($group);
		$this->entityManager->flush();

		return UserGroupResource::fromEntity($group);
	}

	private function delete(int|string|null $id): null
	{
		if (null === $id) {
			return null;
		}
		$group = $this->userGroupRepository->find($id, null, null, ['filterBySite' => false]);
		if (!$group instanceof UserGroup) {
			return null;
		}

		$this->assertCanMutateGroup($group, $this->isCurrentUserGlobalAdmin());

		if ($group->isSystem()) {
			throw new ConflictHttpException(sprintf('System user group "%s" cannot be deleted.', $group->getName()));
		}

		$this->entityManager->remove($group);
		$this->entityManager->flush();

		return null;
	}

	private function assertCanMutateGroup(UserGroup $group, bool $isGlobalAdmin): void
	{
		if ($isGlobalAdmin) {
			return;
		}
		$user = $this->security?->getUser();
		if (!$user instanceof User || !SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('You do not have permission to modify this user group.');
		}
		$currentSite = SiteRegistry::getCurrent();
		$currentSiteId = null !== $currentSite->getId() ? (int) $currentSite->getId() : 0;
		$groupSiteId = (int) $group->getSiteId();
		if ($groupSiteId <= 0 || $groupSiteId !== $currentSiteId || true !== $this->siteAccessPolicy?->canManageSite($user, $currentSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			throw new AccessDeniedHttpException('You do not have permission to modify this user group.');
		}
	}

	private function isCurrentUserGlobalAdmin(): bool
	{
		$user = $this->security?->getUser();

		return $user instanceof User && true === $this->siteAccessPolicy?->isGlobalAdmin($user);
	}
}
