<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Reusable;

use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;
use iikiti\CMS\Web\BlockEditor\Render\BlockTreeViolation;
use iikiti\CMS\Web\BlockEditor\Render\ContextAwareBlockTreeValidatorInterface;

/**
 * Save-time validator for `synced_component` references:
 * - Verifies every referenced `componentId` exists, has kind `synced`, and is
 *   accessible to the target's `site_id` (`0` or matching site).
 * - Rejects direct self-references and transitive cycles when saving a
 *   `reusable_block` (using both the incoming tree and `reusable_block_usages`).
 */
final readonly class SyncedComponentTreeValidator implements ContextAwareBlockTreeValidatorInterface
{
	public function __construct(
		private ReusableBlockRepository $reusableBlocks,
		private ReusableBlockUsageRepository $usages,
	) {
	}

	#[\Override]
	public function validateForContext(
		array $tree,
		string $contextType,
		int $contextId,
		int $siteId,
	): ?BlockTreeViolation {
		$referenced = [];
		foreach ($tree as $regionId => $nodes) {
			$this->collectRefs($nodes, (string) $regionId, $referenced);
		}

		if ([] === $referenced) {
			return null;
		}

		$ids = array_values(array_unique(array_column($referenced, 'componentId')));
		$loaded = $this->reusableBlocks->findByIdsForSite($ids, $siteId);

		$ancestors = 'reusable_block' === $contextType && $contextId > 0
			? $this->collectAncestors($contextId)
			: [];

		foreach ($referenced as $ref) {
			$componentId = $ref['componentId'];
			if ($componentId <= 0) {
				return new BlockTreeViolation(
					$ref['region'],
					$ref['index'],
					'synced_component',
					'Synced component block requires a valid componentId.',
				);
			}

			$component = $loaded[$componentId] ?? null;
			if (!$component instanceof ReusableBlock || !$component->isSynced()) {
				return new BlockTreeViolation(
					$ref['region'],
					$ref['index'],
					'synced_component',
					sprintf('Synced component #%d does not exist or is not accessible in this site.', $componentId),
				);
			}

			if ('reusable_block' === $contextType && $contextId > 0) {
				if ($componentId === $contextId || isset($ancestors[$componentId])) {
					return new BlockTreeViolation(
						$ref['region'],
						$ref['index'],
						'synced_component',
						sprintf('Synced component #%d cannot reference itself directly or transitively.', $componentId),
					);
				}
			}
		}

		return null;
	}

	/**
	 * @param array<mixed>                                               $nodes
	 * @param list<array{componentId:int, region:string, index:int}>     $out
	 */
	private function collectRefs(array $nodes, string $regionId, array &$out): void
	{
		$position = 0;
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				++$position;
				continue;
			}
			if ('synced_component' === ($node['type'] ?? null)) {
				$rawId = $node['content']['componentId'] ?? null;
				$out[] = [
					'componentId' => is_numeric($rawId) ? (int) $rawId : 0,
					'region' => $regionId,
					'index' => $position,
				];
			}
			if (is_array($node['children'] ?? null)) {
				$this->collectRefs($node['children'], $regionId, $out);
			}
			++$position;
		}
	}

	/**
	 * Collects all `reusable_block` IDs that transitively embed `$rootId` so
	 * saving `$rootId` with a reference to any ancestor is rejected.
	 *
	 * @return array<int, true>
	 */
	private function collectAncestors(int $rootId): array
	{
		$visited = [$rootId => true];
		$queue = [$rootId];

		while ([] !== $queue) {
			$current = array_shift($queue);
			foreach ($this->usages->findParentReusableBlockIds($current) as $parentId) {
				if (!isset($visited[$parentId])) {
					$visited[$parentId] = true;
					$queue[] = $parentId;
				}
			}
		}

		return $visited;
	}
}
