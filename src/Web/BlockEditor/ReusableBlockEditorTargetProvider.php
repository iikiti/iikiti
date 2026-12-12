<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;

final class ReusableBlockEditorTargetProvider implements BlockEditorTargetProviderInterface
{
	public function contextType(): string
	{
		return 'reusable_block';
	}

	public function supports(string $contextType): bool
	{
		return 'reusable_block' === $contextType;
	}

	public function contentKeys(): BlockContentKeys
	{
		return BlockContentKeys::forContext('reusable_block');
	}

	public function load(EntityManagerInterface $em, int $id): ?DbObject
	{
		$repo = $em->getRepository(ReusableBlock::class);
		$object = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);

		return $object instanceof ReusableBlock ? $object : null;
	}

	public function canAccessContext(User $user, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		return new ContentAccessPolicy($pc, $siteAccessPolicy)->canAccessContext($user, 'reusable_block', $action);
	}

	public function canAccessTarget(User $user, DbObject $target, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		return new ContentAccessPolicy($pc, $siteAccessPolicy)->canAccessTarget($user, 'reusable_block', $action, $target);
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
		return 'ReusableBlock';
	}
}
