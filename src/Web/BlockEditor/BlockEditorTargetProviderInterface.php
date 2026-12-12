<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Allows core and plugins to register block-editor targets (beyond core
 * `page`/`object`, `template`, `reusable_block`), including loading,
 * authorization, content keys, and optional block palette filtering.
 */
#[AutoconfigureTag('iikiti.cms.block_editor_target')]
interface BlockEditorTargetProviderInterface
{
	/** Canonical context type (e.g. `object`, `template`, `reusable_block`, `email_template`). */
	public function contextType(): string;

	public function supports(string $contextType): bool;

	public function contentKeys(): BlockContentKeys;

	public function load(EntityManagerInterface $em, int $id): ?DbObject;

	/**
	 * @param 'read'|'write'|'publish' $action
	 */
	public function canAccessContext(User $user, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool;

	/**
	 * @param 'read'|'write'|'publish' $action
	 */
	public function canAccessTarget(User $user, DbObject $target, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool;

	/**
	 * Optional block type allowlist for `/api/editor/context` palette filtering.
	 * Return `null` to allow all registered block types.
	 *
	 * @return list<string>|null
	 */
	public function allowedBlockTypes(): ?array;

	/**
	 * Optional root-level block type allowlist. Return `null` to use default RootContainerRule (`container`).
	 *
	 * @return list<string>|null
	 */
	public function allowedRootTypes(): ?array;

	public function auditObjectType(): string;
}
