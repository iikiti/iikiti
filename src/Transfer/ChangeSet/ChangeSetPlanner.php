<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\ChangeSet;

use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;

/**
 * Dual-hash 3-way ChangeSet planner (O(n) over keyed hash maps) with topological
 * dependency ordering and cycle detection.
 */
final class ChangeSetPlanner
{
	public function __construct(
		private readonly ?ConfigCodecRegistry $codecs = null,
	) {
	}

	/**
	 * @param list<ConfigItem>                                             $sourceItems
	 * @param list<ConfigItem>                                             $targetItems
	 * @param array<string, array{sourceHash: string, targetHash: string}> $baseState   keyed by `"<type>:<key>"`
	 */
	public function plan(
		string $sourceLabel,
		array $sourceItems,
		array $targetItems,
		array $baseState = [],
		bool $detectDrift = false,
		bool $proposeDeletes = true,
	): ChangeSet {
		$sourceByKey = [];
		foreach ($sourceItems as $item) {
			$sourceByKey[self::stateKey($item->type, $item->key)] = $item;
		}
		$targetByKey = [];
		foreach ($targetItems as $item) {
			$targetByKey[self::stateKey($item->type, $item->key)] = $item;
		}

		$allKeys = array_unique([...array_keys($sourceByKey), ...array_keys($targetByKey), ...array_keys($baseState)]);
		sort($allKeys, SORT_STRING);

		/** @var list<ChangeItem> $items */
		$items = [];
		foreach ($allKeys as $key) {
			$source = $sourceByKey[$key] ?? null;
			$target = $targetByKey[$key] ?? null;
			$base = $baseState[$key] ?? null;

			$baseSourceHash = $base['sourceHash'] ?? null;
			$baseTargetHash = $base['targetHash'] ?? null;

			if (null !== $source && null === $target) {
				if (null !== $base && $source->hash === $baseSourceHash && $detectDrift) {
					$items[] = new ChangeItem(ChangeAction::DRIFT, $source->ref(), $source, null, $baseSourceHash, $baseTargetHash, reason: 'Deleted from target since last apply.');
				} else {
					$items[] = new ChangeItem(ChangeAction::CREATE, $source->ref(), $source, null, $baseSourceHash, $baseTargetHash);
				}
				continue;
			}

			if (null === $source && null !== $target) {
				if ($detectDrift) {
					$items[] = new ChangeItem(ChangeAction::DRIFT, $target->ref(), null, $target, $baseSourceHash, $baseTargetHash, reason: 'Present in target but unmanaged in source.');
				} elseif ($proposeDeletes && null !== $base) {
					$targetChanged = $target->hash !== $baseTargetHash;
					if ($targetChanged) {
						$items[] = new ChangeItem(ChangeAction::CONFLICT, $target->ref(), null, $target, $baseSourceHash, $baseTargetHash, destructive: true, reason: 'Deleted in source but modified in target.');
					} else {
						$items[] = new ChangeItem(ChangeAction::DELETE, $target->ref(), null, $target, $baseSourceHash, $baseTargetHash, destructive: true, reason: 'Removed from source.');
					}
				}
				continue;
			}

			if (!$target instanceof ConfigItem) {
				continue;
			}

			// Converge-on-equal: identical hashes never produce a conflict or redundant write.
			if ($source->hash === $target->hash) {
				$items[] = new ChangeItem(ChangeAction::UNCHANGED, $source->ref(), $source, $target, $baseSourceHash, $baseTargetHash);
				continue;
			}

			if (null === $base) {
				if ($detectDrift) {
					$items[] = new ChangeItem(ChangeAction::DRIFT, $target->ref(), $source, $target, null, null, reason: 'Differs from source with no recorded baseline.');
				} else {
					$items[] = new ChangeItem(ChangeAction::UPDATE, $source->ref(), $source, $target, null, null);
				}
				continue;
			}

			$sourceChanged = $source->hash !== $baseSourceHash;
			$targetChanged = $target->hash !== $baseTargetHash;

			if ($sourceChanged && $targetChanged) {
				$items[] = new ChangeItem(ChangeAction::CONFLICT, $source->ref(), $source, $target, $baseSourceHash, $baseTargetHash, reason: 'Modified in both source and target since last apply.');
			} elseif ($targetChanged) {
				if ($detectDrift) {
					$items[] = new ChangeItem(ChangeAction::DRIFT, $target->ref(), $source, $target, $baseSourceHash, $baseTargetHash, reason: 'Modified in target outside managed source.');
				} else {
					$items[] = new ChangeItem(ChangeAction::CONFLICT, $source->ref(), $source, $target, $baseSourceHash, $baseTargetHash, reason: 'Target has unmanaged local modifications.');
				}
			} elseif ($sourceChanged) {
				$items[] = new ChangeItem(ChangeAction::UPDATE, $source->ref(), $source, $target, $baseSourceHash, $baseTargetHash);
			} else {
				$items[] = new ChangeItem(ChangeAction::UNCHANGED, $source->ref(), $source, $target, $baseSourceHash, $baseTargetHash);
			}
		}

		return new ChangeSet($sourceLabel, $this->sortTopologically($items));
	}

	public static function stateKey(string $type, string $key): string
	{
		return sprintf('%s:%s', $type, $key);
	}

	/**
	 * Orders items dependencies-first (DFS) and fails closed on dependency cycles.
	 *
	 * @param list<ChangeItem> $items
	 *
	 * @return list<ChangeItem>
	 */
	private function sortTopologically(array $items): array
	{
		if (null === $this->codecs || count($items) <= 1) {
			return $items;
		}

		$byKey = [];
		foreach ($items as $item) {
			$byKey[self::stateKey($item->ref->type, $item->ref->key)] = $item;
		}

		/** @var array<string, int> $state 0=unvisited, 1=visiting, 2=done */
		$state = [];
		/** @var list<ChangeItem> $ordered */
		$ordered = [];

		$visit = function (string $key) use (&$visit, &$state, &$ordered, $byKey): void {
			$current = $state[$key] ?? 0;
			if (2 === $current) {
				return;
			}
			if (1 === $current) {
				throw new \LogicException(sprintf('Circular config dependency detected involving "%s".', $key));
			}
			$state[$key] = 1;
			$item = $byKey[$key];
			if (null !== $item->sourceItem) {
				$codec = $this->codecs->get($item->ref->type);
				if (null !== $codec) {
					/** @var ConfigRef $dep */
					foreach ($codec->dependencies($item->sourceItem) as $dep) {
						$depKey = self::stateKey($dep->type, $dep->key);
						if (isset($byKey[$depKey])) {
							$visit($depKey);
						}
					}
				}
			}
			$state[$key] = 2;
			$ordered[] = $item;
		};

		foreach (array_keys($byKey) as $key) {
			$visit($key);
		}

		// Delete dependents before parents while creating/updating parents before dependents.
		$nonDeletes = [];
		$deletes = [];
		foreach ($ordered as $item) {
			if (ChangeAction::DELETE === $item->action) {
				$deletes[] = $item;
			} else {
				$nonDeletes[] = $item;
			}
		}

		return [...$nonDeletes, ...array_reverse($deletes)];
	}
}
