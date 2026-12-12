<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\LinkGraph;

/**
 * Immutable representation of an internal or external link extracted from a
 * CMS object's block tree, rich-text HTML, or navigation menu.
 */
final readonly class ExtractedLink
{
	public const SCOPE_INTERNAL = 'internal';
	public const SCOPE_EXTERNAL = 'external';

	public function __construct(
		public string $sourceType,
		public int $sourceId,
		public string $sourceTitle,
		public ?string $sourcePath,
		public ?string $blockId,
		public string $url,
		public string $scope,
		public string $anchorText = '',
	) {
	}
}
