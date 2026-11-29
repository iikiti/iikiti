<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Sanitize;

/**
 * Recursively sanitizes rich-text HTML payloads inside block trees before
 * persisting drafts/reusable blocks or rendering editor fragments.
 */
final readonly class BlockTreeSanitizer
{
	public function __construct(
		private RichTextSanitizer $richTextSanitizer,
	) {
	}

	/**
	 * @param array<string, mixed> $tree
	 *
	 * @return array<string, mixed>
	 */
	public function sanitizeTree(array $tree): array
	{
		$out = [];
		foreach ($tree as $regionId => $nodes) {
			if (is_array($nodes)) {
				$out[$regionId] = $this->sanitizeNodeList($nodes);
			} else {
				$out[$regionId] = $nodes;
			}
		}

		return $out;
	}

	/**
	 * @param array<mixed> $nodes
	 *
	 * @return list<array<string, mixed>>
	 */
	public function sanitizeNodeList(array $nodes): array
	{
		$out = [];
		foreach ($nodes as $node) {
			if (is_array($node)) {
				$out[] = $this->sanitizeNode($node);
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $node
	 *
	 * @return array<string, mixed>
	 */
	public function sanitizeNode(array $node): array
	{
		$type = (string) ($node['type'] ?? '');
		if ('text' === $type && is_array($node['content'] ?? null)) {
			$content = $node['content'];
			if (is_string($content['content'] ?? null)) {
				$content['content'] = $this->richTextSanitizer->sanitize($content['content']);
				$node['content'] = $content;
			}
		}

		if (is_array($node['children'] ?? null)) {
			$node['children'] = $this->sanitizeNodeList($node['children']);
		}

		return $node;
	}
}
