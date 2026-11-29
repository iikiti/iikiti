<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;

/**
 * Single implementation of "may this user read/write/publish this editable
 * content". Editing a page's content goes through its template, so Page access
 * is sufficient for template content too (this mirrors the editor bootstrap
 * gate; otherwise editors would boot into the editor and every save would 403).
 */
final readonly class ContentAccessPolicy
{
	public function __construct(
		private PermissionChecker $permissionChecker,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	/** Type-level check, before any target is loaded. */
	public function canAccessContext(User $user, string $contextType, string $action): bool
	{
		if ('template' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'Template', $action) ||
				$this->permissionChecker->canAccess($user, 'Page', $action);
		}
		if ('reusable_block' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'ReusableBlock', $action) ||
				$this->permissionChecker->canAccess($user, 'Template', $action) ||
				$this->permissionChecker->canAccess($user, 'Page', $action);
		}
		if (in_array($contextType, ['page', 'object'], true)) {
			return $this->permissionChecker->canAccess($user, 'Page', $action);
		}

		return false;
	}

	/** Target-level check, honouring per-object ACLs, site isolation, and site_id=0 global-admin writes. */
	public function canAccessTarget(User $user, string $contextType, string $action, DbObject $target): bool
	{
		$targetSiteId = (int) $target->getSiteId();
		if ($targetSiteId > 0 && SiteRegistry::hasCurrent()) {
			$currentSiteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
			if ($currentSiteId > 0 && $targetSiteId !== $currentSiteId && (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user))) {
				return false;
			}
		}

		if ('read' !== $action && 0 === $targetSiteId && in_array($contextType, ['template', 'reusable_block'], true)) {
			if (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				return false;
			}
		}

		if ('template' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'Template', $action, $target) ||
				$this->permissionChecker->canAccess($user, 'Page', $action, $target);
		}
		if ('reusable_block' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'ReusableBlock', $action, $target) ||
				$this->permissionChecker->canAccess($user, 'Template', $action, $target) ||
				$this->permissionChecker->canAccess($user, 'Page', $action, $target);
		}
		if (in_array($contextType, ['page', 'object'], true)) {
			return $this->permissionChecker->canAccess($user, 'Page', $action, $target);
		}

		return false;
	}
}
