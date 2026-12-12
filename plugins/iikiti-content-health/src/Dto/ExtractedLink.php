<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Dto;

final readonly class ExtractedLink
{
	public function __construct(
		public string $sourceType,
		public int $sourceId,
		public string $sourceTitle,
		public ?string $sourcePath,
		public ?string $blockId,
		public string $targetUrl,
		public string $scope,
	) {
	}
}
