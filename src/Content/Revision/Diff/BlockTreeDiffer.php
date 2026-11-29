<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Diff;

use iikiti\CMS\Content\Revision\RevisionSnapshot;

/**
 * Pure structural diff of two {@see RevisionSnapshot}s.
 *
 * Blocks are matched by stable `id` across regions and nesting levels (with a
 * positional fallback when `id` is missing). Output is capped at MAX_CHANGES so
 * pathological trees cannot exhaust memory or response limits.
 */
final class BlockTreeDiffer
{
	public const MAX_CHANGES = 2000;

	public function diff(RevisionSnapshot $from, RevisionSnapshot $to): RevisionDiff
	{
		$blockChanges = [];
		$settingsChanges = [];
		$count = 0;
		$truncated = false;

		$fromIndex = $this->indexTree($from->blocks ?? []);
		$toIndex = $this->indexTree($to->blocks ?? []);

		foreach ($toIndex as $id => $toEntry) {
			if (!isset($fromIndex[$id])) {
				$this->push($blockChanges, $count, $truncated, [
					'kind' => 'added',
					'region' => $toEntry['region'],
					'blockId' => $id,
					'blockType' => $toEntry['type'],
					'toIndex' => $toEntry['index'],
					'toParentId' => $toEntry['parentId'],
				]);
				continue;
			}

			$fromEntry = $fromIndex[$id];
			if (
				$fromEntry['region'] !== $toEntry['region']
				|| $fromEntry['parentId'] !== $toEntry['parentId']
				|| $fromEntry['index'] !== $toEntry['index']
			) {
				$this->push($blockChanges, $count, $truncated, [
					'kind' => 'moved',
					'region' => $toEntry['region'],
					'fromRegion' => $fromEntry['region'],
					'blockId' => $id,
					'blockType' => $toEntry['type'],
					'fromParentId' => $fromEntry['parentId'],
					'toParentId' => $toEntry['parentId'],
					'fromIndex' => $fromEntry['index'],
					'toIndex' => $toEntry['index'],
				]);
			}

			$this->diffAssoc(
				$this->blockProps($fromEntry['node']),
				$this->blockProps($toEntry['node']),
				'',
				function (array $change) use (&$blockChanges, &$count, &$truncated, $toEntry, $id): void {
					$this->push($blockChanges, $count, $truncated, [
						'kind' => 'changed',
						'region' => $toEntry['region'],
						'blockId' => $id,
						'blockType' => $toEntry['type'],
						'path' => $change['path'],
						'from' => $change['from'],
						'to' => $change['to'],
						'fromPlain' => $change['fromPlain'],
						'toPlain' => $change['toPlain'],
					]);
				},
				$truncated,
			);
			if ($truncated) {
				break;
			}
		}

		if (!$truncated) {
			foreach ($fromIndex as $id => $fromEntry) {
				if (!isset($toIndex[$id])) {
					$this->push($blockChanges, $count, $truncated, [
						'kind' => 'removed',
						'region' => $fromEntry['region'],
						'blockId' => $id,
						'blockType' => $fromEntry['type'],
						'fromIndex' => $fromEntry['index'],
						'fromParentId' => $fromEntry['parentId'],
					]);
					if ($truncated) {
						break;
					}
				}
			}
		}

		if (!$truncated) {
			$this->diffAssoc(
				$from->settings,
				$to->settings,
				'',
				function (array $change) use (&$settingsChanges, &$count, &$truncated): void {
					$this->push($settingsChanges, $count, $truncated, $change);
				},
				$truncated,
			);
		}

		return new RevisionDiff($blockChanges, $settingsChanges, $truncated, $count);
	}

	/**
	 * @param array<string,mixed> $tree
	 *
	 * @return array<string,array{region:string, parentId:?string, index:int, type:string, node:array<string,mixed>}>
	 */
	private function indexTree(array $tree): array
	{
		$index = [];
		foreach ($tree as $region => $nodes) {
			if (!is_array($nodes)) {
				continue;
			}
			$this->indexNodes($region, null, $nodes, $index);
		}

		return $index;
	}

	/**
	 * @param array<mixed>                                                                                    $nodes
	 * @param array<string,array{region:string, parentId:?string, index:int, type:string, node:array<mixed>}> $index
	 */
	private function indexNodes(string $region, ?string $parentId, array $nodes, array &$index): void
	{
		foreach (array_values($nodes) as $position => $node) {
			if (!is_array($node)) {
				continue;
			}
			$rawId = $node['id'] ?? null;
			$id = is_string($rawId) && '' !== $rawId ? $rawId : sprintf('@pos:%s:%s:%d', $region, $parentId ?? 'root', $position);
			$index[$id] = [
				'region' => $region,
				'parentId' => $parentId,
				'index' => $position,
				'type' => is_string($node['type'] ?? null) ? $node['type'] : 'unknown',
				'node' => $node,
			];
			if (is_array($node['children'] ?? null)) {
				$this->indexNodes($region, $id, $node['children'], $index);
			}
		}
	}

	/**
	 * @param array<mixed> $node
	 *
	 * @return array<mixed>
	 */
	private function blockProps(array $node): array
	{
		unset($node['id'], $node['children']);

		return $node;
	}

	/**
	 * @param array<mixed>                        $from
	 * @param array<mixed>                        $to
	 * @param callable(array<string,mixed>): void $emit
	 */
	private function diffAssoc(array $from, array $to, string $prefix, callable $emit, bool &$truncated): void
	{
		$keys = array_unique([...array_keys($from), ...array_keys($to)]);
		foreach ($keys as $key) {
			if ($truncated) {
				return;
			}
			$path = '' === $prefix ? (string) $key : $prefix.'.'.(string) $key;
			$inFrom = array_key_exists($key, $from);
			$inTo = array_key_exists($key, $to);

			if (!$inFrom) {
				$emit([
					'kind' => 'added',
					'path' => $path,
					'from' => null,
					'to' => $to[$key],
					'fromPlain' => null,
					'toPlain' => $this->extractPlain($to[$key]),
				]);
				continue;
			}
			if (!$inTo) {
				$emit([
					'kind' => 'removed',
					'path' => $path,
					'from' => $from[$key],
					'to' => null,
					'fromPlain' => $this->extractPlain($from[$key]),
					'toPlain' => null,
				]);
				continue;
			}

			$a = $from[$key];
			$b = $to[$key];
			if ($a === $b) {
				continue;
			}

			if (is_array($a) && is_array($b) && (!array_is_list($a) || !array_is_list($b))) {
				$this->diffAssoc($a, $b, $path, $emit, $truncated);
				continue;
			}

			$emit([
				'kind' => 'changed',
				'path' => $path,
				'from' => $a,
				'to' => $b,
				'fromPlain' => $this->extractPlain($a),
				'toPlain' => $this->extractPlain($b),
			]);
		}
	}

	private function extractPlain(mixed $value): ?string
	{
		if (!is_string($value)) {
			return null;
		}
		if (!str_contains($value, '<')) {
			return $value;
		}
		$text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim((string) preg_replace('/\s+/u', ' ', $text));
	}

	/**
	 * @param list<array<string,mixed>> $target
	 * @param array<string,mixed>       $entry
	 */
	private function push(array &$target, int &$count, bool &$truncated, array $entry): void
	{
		if ($count >= self::MAX_CHANGES) {
			$truncated = true;

			return;
		}
		$target[] = $entry;
		++$count;
	}
}
