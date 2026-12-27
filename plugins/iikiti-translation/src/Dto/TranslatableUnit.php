<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Dto;

final readonly class TranslatableUnit
{
	public function __construct(
		public string $unitId,
		public string $label,
		public string $sourceText,
		public ?string $targetText,
		public bool $isHtml = false,
		public ?string $blockId = null,
		public ?string $field = null,
		public string $kind = 'property',
	) {
	}

	/**
	 * @return array{
	 *     unitId: string,
	 *     label: string,
	 *     sourceText: string,
	 *     targetText: ?string,
	 *     isHtml: bool,
	 *     blockId: ?string,
	 *     field: ?string,
	 *     kind: string,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'unitId' => $this->unitId,
			'label' => $this->label,
			'sourceText' => $this->sourceText,
			'targetText' => $this->targetText,
			'isHtml' => $this->isHtml,
			'blockId' => $this->blockId,
			'field' => $this->field,
			'kind' => $this->kind,
		];
	}
}
