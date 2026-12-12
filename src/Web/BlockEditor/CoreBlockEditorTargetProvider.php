<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;

final class CoreBlockEditorTargetProvider implements BlockEditorTargetProviderInterface
{
	public function contextType(): string
	{
		return 'object';
	}

	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['object', 'page'], true);
	}

	public function contentKeys(): BlockContentKeys
	{
		return BlockContentKeys::forContext('object');
	}

	public function load(EntityManagerInterface $em, int $id): ?DbObject
	{
		$object = $em->find(DbObject::class, $id);
		if (!$object instanceof Page && !$object instanceof CustomContentEntry) {
			return null;
		}

		return $object;
	}

	public function canAccessContext(User $user, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		return new ContentAccessPolicy($pc, $siteAccessPolicy)->canAccessContext($user, 'object', $action);
	}

	public function canAccessTarget(User $user, DbObject $target, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		return new ContentAccessPolicy($pc, $siteAccessPolicy)->canAccessTarget($user, 'object', $action, $target);
	}

	public function allowedBlockTypes(): ?array
	{
		return null;
	}

	public function allowedRootTypes(): ?array
	{
		return null;
	}

	public function auditObjectType(): string
	{
		return 'Page';
	}
}
