<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Prompt;

use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;

/**
 * Builds a compact catalog of site-accessible `synced` Reusable Blocks so the
 * LLM can emit `synced_component` blocks referencing existing components while
 * excluding self and transitive ancestors when editing a `reusable_block`.
 */
final readonly class ReusableBlockCatalogBuilder
{
	private const MAX_ITEMS = 50;

	public function __construct(
		private ReusableBlockRepository $reusableBlocks,
		private ReusableBlockUsageRepository $usages,
	) {
	}

	/**
	 * @return list<array{id:int, title:string, category:?string, description:?string, rootType:string}>
	 */
	public function build(int $siteId, string $contextType, int $contextId): array
	{
		$excludedIds = [];
		if ('reusable_block' === $contextType && $contextId > 0) {
			$excludedIds = $this->collectSelfAndAncestors($contextId);
		}

		$candidates = $this->reusableBlocks->findAvailableForSite(
			siteId: $siteId,
			kind: ReusableBlock::KIND_SYNCED,
		);

		$catalog = [];
		foreach ($candidates as $block) {
			$id = $block->getId();
			if (null === $id) {
				continue;
			}
			$intId = (int) $id;
			if (isset($excludedIds[$intId])) {
				continue;
			}
			$catalog[] = [
				'id' => $intId,
				'title' => mb_substr($block->getTitle(), 0, 120, 'UTF-8'),
				'category' => $block->getCategory(),
				'description' => null !== $block->getDescription() ? mb_substr($block->getDescription(), 0, 200, 'UTF-8') : null,
				'rootType' => $block->getRootType() ?? 'container',
			];
			if (count($catalog) >= self::MAX_ITEMS) {
				break;
			}
		}

		return $catalog;
	}

	/**
	 * @return array<int,true>
	 */
	private function collectSelfAndAncestors(int $rootId): array
	{
		$excluded = [$rootId => true];
		$frontier = [$rootId];

		while ([] !== $frontier) {
			$next = [];
			foreach ($frontier as $componentId) {
				foreach ($this->usages->findByReusableBlockId($componentId) as $usage) {
					if ('reusable_block' !== $usage->getContextType()) {
						continue;
					}
					$parentId = (int) $usage->getContextId();
					if (!isset($excluded[$parentId])) {
						$excluded[$parentId] = true;
						$next[] = $parentId;
					}
				}
			}
			$frontier = $next;
		}

		return $excluded;
	}
}
