<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;

/**
 * Determines whether a user is authorized to take over an active exclusive
 * block editor lock or change a target's editing mode.
 */
final readonly class EditorLockAccessPolicy
{
	public function __construct(
		private PermissionChecker $permissionChecker,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	/**
	 * Whether `$user` may forcefully take over another user's lock or modify
	 * a target's editing mode (global admin or `publish` permission on target).
	 */
	public function canForceTakeover(User $user, string $contextType, DbObject $target): bool
	{
		if (null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		$policy = new ContentAccessPolicy($this->permissionChecker, $this->siteAccessPolicy);

		return $policy->canAccessTarget($user, $contextType, 'publish', $target);
	}

	public function canTakeover(User $user, string $contextType, DbObject $target, ?int $holderUserId): bool
	{
		$userId = (int) ($user->getId() ?? 0);
		if (null !== $holderUserId && $userId > 0 && $holderUserId === $userId) {
			return true;
		}

		return $this->canForceTakeover($user, $contextType, $target);
	}
}
