<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

use iikiti\CMS\Content\Release\Preview\ReleasePreviewOverlayBag;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension contract allowing core subsystems and plugins to participate in
 * Coordinated Content Releases (staging, conflict detection, atomic publish,
 * grouped rollback, and in-memory site-wide preview overlays).
 */
#[AutoconfigureTag('iikiti.cms.release_item_adapter')]
interface ReleaseItemAdapterInterface
{
	public function getAdapterKey(): string;

	/** @return list<string> */
	public function getSupportedTargetTypes(): array;

	/**
	 * Lower priority executes first on publish and last on rollback.
	 * Recommended bands: DAM (10) -> ReusableBlocks/Templates (20) -> Pages/Entries (30) -> Menus (40) -> Redirects (50) -> Promotions (60).
	 */
	public function getExecutionPriority(): int;

	public function isAvailableForSite(Site $site): bool;

	/**
	 * @param 'read'|'write'|'publish' $action
	 */
	public function authorizeItem(User $actor, Site $site, string $targetType, ?int $targetId, string $operation, string $action = 'write'): void;

	public function validateAndNormalize(Site $site, ReleaseItemDraftInput $input): NormalizedReleaseItem;

	public function captureBaseline(Site $site, ContentReleaseItem $item): ReleaseItemBaseline;

	public function detectConflict(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict;

	/** @return array<string, mixed> */
	public function describeDiff(Site $site, ContentReleaseItem $item): array;

	/**
	 * Applies the staged change inside the shared atomic publish transaction.
	 * Returns the rollback snapshot array to persist on the ContentReleaseItem.
	 *
	 * @return array<string, mixed>
	 */
	public function applyPublish(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): array;

	/**
	 * Reverts the published change inside the shared atomic rollback transaction
	 * using {@see ContentReleaseItem::getRollbackSnapshot()}.
	 */
	public function applyRollback(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): void;

	/**
	 * Detects whether the live entity was modified after this release published it.
	 */
	public function detectPostReleaseDivergence(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict;

	/**
	 * Runs after the DB transaction commits (cache invalidation, search reindex, domain events).
	 *
	 * @param 'publish'|'rollback' $phase
	 */
	public function afterCommit(Site $site, ContentReleaseItem $item, string $phase, ReleaseExecutionContext $ctx): void;

	/**
	 * Populates read-only in-memory preview overlays for site-wide Release Preview.
	 */
	public function buildPreviewOverlay(Site $site, ContentReleaseItem $item, ReleasePreviewOverlayBag $bag): void;
}
