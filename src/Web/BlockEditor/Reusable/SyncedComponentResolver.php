<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Reusable;

use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewContext;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;

/**
 * Batch-prefetches all `ReusableBlock` (kind `synced`) trees transitively
 * referenced by a block tree before rendering, enforcing site isolation,
 * live/draft/preview visibility, cycle guards, and diamond-DAG expansion caps.
 */
final class SyncedComponentResolver
{
	public const MAX_DEPTH = 8;
	public const MAX_UNIQUE = 64;
	public const MAX_TOTAL_EXPANSIONS = 128;

	public function __construct(
		private readonly ReusableBlockRepository $reusableBlocks,
		private readonly ?ContentObjectAccessGuard $accessGuard = null,
		private readonly ?ReleasePreviewContext $releasePreview = null,
	) {
	}

	/**
	 * Prefetches all `synced_component` definitions referenced in `$nodes` (and
	 * `$context->dynamicBlocks`) up to `MAX_DEPTH` and `MAX_UNIQUE` and attaches
	 * their resolved render descriptors to `$context`.
	 *
	 * @param array<mixed> $nodes
	 */
	public function prefetchForNodes(array $nodes, BlockRenderContext $context): BlockRenderContext
	{
		$siteId = $this->siteIdFor($context);
		$useDrafts = $context->editorMode || $context->useDrafts;
		$resolved = $context->prefetchedSyncedComponents;

		$pendingIds = $this->collectIds($nodes);
		foreach ($context->dynamicBlocks as $dynamicNodes) {
			foreach ($this->collectIds($dynamicNodes) as $id) {
				$pendingIds[] = $id;
			}
		}

		$depth = 0;
		while ([] !== $pendingIds && $depth < self::MAX_DEPTH && count($resolved) < self::MAX_UNIQUE) {
			$missing = [];
			foreach (array_values(array_unique($pendingIds)) as $id) {
				if ($id > 0 && !array_key_exists($id, $resolved)) {
					$missing[] = $id;
				}
			}
			$missing = array_slice($missing, 0, self::MAX_UNIQUE - count($resolved));
			if ([] === $missing) {
				break;
			}

			$loaded = $this->reusableBlocks->findByIdsForSite($missing, $siteId);
			$nextIds = [];
			foreach ($missing as $id) {
				$block = $loaded[$id] ?? null;
				if (!$block instanceof ReusableBlock || !$block->isSynced()) {
					$resolved[$id] = null;
					continue;
				}

				$overlay = true === $this->releasePreview?->isActive() ? $this->releasePreview->getOverlay() : null;
				if (null !== $overlay && $overlay->isObjectExcluded($id)) {
					$resolved[$id] = null;
					continue;
				}

				$isVisible = (null !== $overlay && $overlay->isObjectIncluded($id)) || $this->isVisible($block, $context, $useDrafts);
				if (!$isVisible) {
					$resolved[$id] = null;
					continue;
				}

				$stagedSnapshot = $overlay?->getObjectSnapshot('reusableblock', $id) ?? $overlay?->getObjectSnapshot('reusable_block', $id);
				$tree = null !== $stagedSnapshot ?
					$stagedSnapshot->blocks :
					($useDrafts ?
						($block->getBlocksDraft() ?? $block->getBlocks() ?? []) :
						(($context->previewMode && null !== $context->previewAt && true !== $block->isPublished()) ?
							($block->getBlocksDraft() ?? $block->getBlocks() ?? []) :
							($block->getBlocks() ?? [])));
				/** @var list<array<string,mixed>> $mainNodes */
				$mainNodes = is_array($tree['main'] ?? null) ? array_values(array_filter($tree['main'], 'is_array')) : [];

				$resolved[$id] = [
					'id' => $id,
					'title' => $block->getTitle(),
					'version' => $block->getDraftVersion(),
					'published' => (bool) $block->isPublished(),
					'nodes' => $mainNodes,
				];

				foreach ($this->collectIds($mainNodes) as $childId) {
					if (!array_key_exists($childId, $resolved)) {
						$nextIds[] = $childId;
					}
				}
			}

			$pendingIds = $nextIds;
			++$depth;
		}

		return $context->withPrefetchedSyncedComponents($resolved);
	}

	/**
	 * Returns all block nodes inside prefetched synced components so asset/embed
	 * prefetchers can scan them in one batch.
	 *
	 * @param array<int, ?array{id:int,title:string,version:int,published:bool,nodes:list<array<string,mixed>>}> $prefetched
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function allPrefetchedNodes(array $prefetched): array
	{
		$all = [];
		foreach ($prefetched as $entry) {
			if (is_array($entry)) {
				foreach ($entry['nodes'] as $node) {
					$all[] = $node;
				}
			}
		}

		return $all;
	}

	/**
	 * @param array<mixed> $nodes
	 *
	 * @return list<int>
	 */
	private function collectIds(array $nodes): array
	{
		$ids = [];
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			if ('synced_component' === ($node['type'] ?? null)) {
				$raw = $node['content']['componentId'] ?? null;
				if (is_numeric($raw) && (int) $raw > 0) {
					$ids[] = (int) $raw;
				}
			}
			if (is_array($node['children'] ?? null)) {
				foreach ($this->collectIds($node['children']) as $childId) {
					$ids[] = $childId;
				}
			}
		}

		return $ids;
	}

	private function isVisible(ReusableBlock $block, BlockRenderContext $context, bool $useDrafts): bool
	{
		if ($useDrafts) {
			return true;
		}

		if ($context->previewMode) {
			// When previewing a Page/Template, embedded synced components must only
			// expose published (or scheduled as-of) state unless the preview directly
			// targets that ReusableBlock itself.
			if ($context->object instanceof ReusableBlock && (int) $context->object->getId() === (int) $block->getId()) {
				return true;
			}

			return null === $this->accessGuard ?
				(bool) $block->isPublished() :
				$this->accessGuard->isPubliclyLive($block, $context->previewAt);
		}

		return null === $this->accessGuard ?
			(bool) $block->isPublished() :
			$this->accessGuard->isPubliclyLive($block);
	}

	private function siteIdFor(BlockRenderContext $context): int
	{
		$site = $context->site;
		if (!$site instanceof Site) {
			try {
				if (SiteRegistry::hasCurrent()) {
					$site = SiteRegistry::getCurrent();
				}
			} catch (\Throwable) {
				$site = null;
			}
		}

		if ($site instanceof Site) {
			return (int) ($site->getId() ?? 0);
		}

		return null !== $context->object ? (int) $context->object->getSiteId() : 0;
	}
}
