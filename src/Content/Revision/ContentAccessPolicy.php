<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;

/**
 * Single implementation of "may this user read/write/publish this editable
 * content". Editing a page's content goes through its template, so Page access
 * is sufficient for template content too (this mirrors the editor bootstrap
 * gate; otherwise editors would boot into the editor and every save would 403).
 */
final readonly class ContentAccessPolicy
{
	public function __construct(private PermissionChecker $permissionChecker)
	{
	}

	/** Type-level check, before any target is loaded. */
	public function canAccessContext(User $user, string $contextType, string $action): bool
	{
		if ('template' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'Template', $action) ||
				$this->permissionChecker->canAccess($user, 'Page', $action);
		}
		if (in_array($contextType, ['page', 'object'], true)) {
			return $this->permissionChecker->canAccess($user, 'Page', $action);
		}

		return false;
	}

	/** Target-level check, honouring per-object ACLs. */
	public function canAccessTarget(User $user, string $contextType, string $action, DbObject $target): bool
	{
		if ('template' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'Template', $action, $target) ||
				$this->permissionChecker->canAccess($user, 'Page', $action, $target);
		}
		if (in_array($contextType, ['page', 'object'], true)) {
			return $this->permissionChecker->canAccess($user, 'Page', $action, $target);
		}

		return false;
	}
}
