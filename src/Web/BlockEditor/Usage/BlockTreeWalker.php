<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Usage;

/**
 * Reusable defensive walker for JSON block trees (`blocks`, `blocks_draft`,
 * `dynamic_blocks`, `dynamic_blocks_draft`).
 */
final class BlockTreeWalker
{
	/**
	 * Walks a list of block nodes depth-first, invoking $visitor($node, $path)
	 * for every array node. If $visitor returns false, traversal stops early.
	 *
	 * @param list<mixed>                                         $nodes
	 * @param callable(array<string, mixed>, string): (bool|void) $visitor
	 */
	public static function walk(array $nodes, callable $visitor, string $prefix = ''): bool
	{
		foreach ($nodes as $idx => $node) {
			/** @var mixed $node */
			if (!is_array($node)) {
				continue;
			}
			/** @var array<string, mixed> $node */
			$path = '' === $prefix ? (string) $idx : $prefix.'.'.$idx;
			if (false === $visitor($node, $path)) {
				return false;
			}
			$children = $node['children'] ?? null;
			if (is_array($children)) {
				if (!self::walk(array_values($children), $visitor, $path.'.children')) {
					return false;
				}
			}
		}

		return true;
	}
}
