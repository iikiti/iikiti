<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

/**
 * Object property names that hold a context's block tree and its counters.
 * Shared by the save workflow and the revision target providers.
 */
final readonly class BlockContentKeys
{
	private function __construct(
		public string $draftKey,
		public string $publishedKey,
		public string $versionKey,
	) {
	}

	/** @param string $contextType `template`, `reusable_block`, or `object` (any other value is treated as `object`) */
	public static function forContext(string $contextType): self
	{
		return 'template' === $contextType || 'reusable_block' === $contextType ?
			new self('blocks_draft', 'blocks', 'draft_version') :
			new self('dynamic_blocks_draft', 'dynamic_blocks', 'dynamic_version');
	}

	public static function custom(string $draftKey, string $publishedKey, string $versionKey): self
	{
		return new self($draftKey, $publishedKey, $versionKey);
	}
}
