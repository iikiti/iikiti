<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Compliance;

/**
 * Plain-text segment extracted from a publishable content object or block tree.
 */
final readonly class ContentTextSegment
{
	public function __construct(
		public string $text,
		public ?string $blockId = null,
		public string $field = 'content',
		public string $regionId = '',
	) {
	}

	/**
	 * @return array{text: string, blockId: ?string, field: string, regionId: string}
	 */
	public function toArray(): array
	{
		return [
			'text' => $this->text,
			'blockId' => $this->blockId,
			'field' => $this->field,
			'regionId' => $this->regionId,
		];
	}
}
