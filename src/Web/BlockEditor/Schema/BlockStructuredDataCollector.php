<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Schema;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Per-request collector for block-level JSON-LD `@graph` nodes populated during
 * the pre-render block-tree pass so `<head>` contributors always receive them
 * even when widget fragments are served from cache.
 */
final class BlockStructuredDataCollector implements ResetInterface
{
	/** @var list<array<string, mixed>> */
	private array $nodes = [];

	/** @var array<string, true> */
	private array $seenIds = [];

	public function reset(): void
	{
		$this->nodes = [];
		$this->seenIds = [];
	}

	/**
	 * @param array<string, mixed> $node
	 */
	public function addNode(array $node): void
	{
		if ([] === $node) {
			return;
		}
		$id = $node['@id'] ?? null;
		if (is_string($id) && '' !== $id) {
			if (isset($this->seenIds[$id])) {
				return;
			}
			$this->seenIds[$id] = true;
		}
		$this->nodes[] = $node;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function all(): array
	{
		return $this->nodes;
	}
}
