<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Describes one kind of revisionable content (templates, page/object block trees,
 * a site's home settings, plugin-owned targets). Targets must be DbObjects so a
 * revision can reference `object_identity` and be removed with its target.
 */
#[AutoconfigureTag('iikiti.cms.revision_target')]
interface RevisionTargetProviderInterface
{
	/** Stable target type stored in `content_revisions.target_type` (e.g. `template`). */
	public function type(): string;

	public function supports(string $type): bool;

	/** @return list<'blocks'|'settings'> content channels this target versions */
	public function channels(): array;

	/** Load the target bypassing the repository query cache (called after the target row is locked). */
	public function load(int $id): ?DbObject;

	/**
	 * @param 'read'|'write'|'publish' $action reading history exposes drafts, so it needs edit rights
	 */
	public function authorize(User $user, DbObject $target, string $action): bool;

	public function snapshot(DbObject $target, RevisionState $state): RevisionSnapshot;

	/** @return array{blocks?:int, settings?:int} current optimistic-concurrency counters per channel */
	public function versions(DbObject $target): array;

	/** Writes the selected channels of $snapshot into the target's draft properties and bumps their counters. */
	public function applyToDraft(DbObject $target, RevisionSnapshot $snapshot, RestoreScope $scope): void;

	/** Promotes the selected draft channels to published and bumps their counters. */
	public function publishChannels(DbObject $target, RestoreScope $scope): void;
}
