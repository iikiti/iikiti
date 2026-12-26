<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

/**
 * Public-safe presentation DTO for a rendered related content item.
 * Never carries internal attribution, scores, or private fields.
 */
final readonly class RelatedItemView
{
	/**
	 * @param array<string, scalar|null> $meta
	 */
	public function __construct(
		public int $id,
		public string $type,
		public string $title,
		public string $url,
		public ?int $imageAssetId = null,
		public string $excerpt = '',
		public array $meta = [],
	) {
	}

	/**
	 * @return array{id: int, type: string, title: string, url: string, imageAssetId: ?int, excerpt: string, meta: array<string, scalar|null>}
	 */
	public function toPublicArray(): array
	{
		return [
			'id' => $this->id,
			'type' => $this->type,
			'title' => $this->title,
			'url' => $this->url,
			'imageAssetId' => $this->imageAssetId,
			'excerpt' => $this->excerpt,
			'meta' => $this->meta,
		];
	}
}
