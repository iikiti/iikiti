<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\UnknownDbObject;

/** Block tree (`dynamic_blocks` + localized variants) and settings of any editable object, e.g. a Page. */
final class ObjectBlocksRevisionTarget extends AbstractBlockRevisionTarget
{
	public function __construct(EntityManagerInterface $entityManager, private readonly ContentAccessPolicy $policy)
	{
		parent::__construct($entityManager);
	}

	#[\Override]
	public function type(): string
	{
		return 'object';
	}

	#[\Override]
	public function load(int $id): ?DbObject
	{
		$target = $this->findFresh(DbObject::class, $id);
		if ($target instanceof UnknownDbObject || (!$target instanceof Page && !$target instanceof CustomContentEntry)) {
			return null;
		}

		return $target;
	}

	#[\Override]
	public function authorize(User $user, DbObject $target, string $action): bool
	{
		return $this->policy->canAccessTarget($user, 'object', 'read' === $action ? 'write' : $action, $target);
	}

	#[\Override]
	public function snapshot(DbObject $target, RevisionState $state): RevisionSnapshot
	{
		$base = parent::snapshot($target, $state);
		if (!$target instanceof Page) {
			return $base;
		}

		$publishedLocales = self::arrayProperty($target, 'dynamic_blocks_locales') ?? [];
		$localized = RevisionState::Published === $state
			? $publishedLocales
			: (self::arrayProperty($target, 'dynamic_blocks_draft_locales') ?? $publishedLocales);

		return new RevisionSnapshot(
			$base->blocks,
			$base->settings,
			[] !== $localized ? $localized : null,
		);
	}

	#[\Override]
	public function applyToDraft(DbObject $target, RevisionSnapshot $snapshot, RestoreScope $scope): void
	{
		parent::applyToDraft($target, $snapshot, $scope);
		if ($target instanceof Page && $scope->includesBlocks() && null !== $snapshot->localizedBlocks) {
			$target->setProperty('dynamic_blocks_draft_locales', $snapshot->localizedBlocks);
		}
	}

	#[\Override]
	public function publishChannels(DbObject $target, RestoreScope $scope, ?string $contentLocale = null): void
	{
		if ($target instanceof Page && null !== $contentLocale && '' !== $contentLocale) {
			if ($scope->includesBlocks()) {
				$draftLocales = self::arrayProperty($target, 'dynamic_blocks_draft_locales') ?? [];
				$liveLocales = self::arrayProperty($target, 'dynamic_blocks_locales') ?? [];
				if (is_array($draftLocales[$contentLocale] ?? null)) {
					$liveLocales[$contentLocale] = $draftLocales[$contentLocale];
					$target->setProperty('dynamic_blocks_locales', $liveLocales);
				}
				$keys = BlockContentKeys::forContext($this->type());
				$target->setProperty($keys->versionKey, self::intProperty($target, $keys->versionKey) + 1);
			}

			return;
		}

		parent::publishChannels($target, $scope);
		if ($target instanceof Page && $scope->includesBlocks()) {
			$draftLocales = self::arrayProperty($target, 'dynamic_blocks_draft_locales');
			if (is_array($draftLocales)) {
				$liveLocales = self::arrayProperty($target, 'dynamic_blocks_locales') ?? [];
				foreach ($draftLocales as $loc => $tree) {
					if (is_array($tree)) {
						$liveLocales[$loc] = $tree;
					}
				}
				$target->setProperty('dynamic_blocks_locales', $liveLocales);
			}
		}
	}
}
