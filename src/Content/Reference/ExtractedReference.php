<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

/**
 * Single outgoing dependency edge emitted by a {@see ReferenceContributorInterface}.
 */
final readonly class ExtractedReference
{
	public function __construct(
		public string $targetType,
		public string $targetId,
		public string $relationType,
		public string $fieldPath = '',
		public bool $isDraft = false,
		public bool $isBroken = false,
		public ?string $brokenReason = null,
		public ?string $targetKey = null,
	) {
	}

	/**
	 * @return array{
	 *   targetType: string,
	 *   targetId: string,
	 *   targetKey: ?string,
	 *   relationType: string,
	 *   fieldPath: string,
	 *   isDraft: bool,
	 *   isBroken: bool,
	 *   brokenReason: ?string,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'targetType' => EntityReferenceTypeAliases::normalize($this->targetType),
			'targetId' => $this->targetId,
			'targetKey' => $this->targetKey,
			'relationType' => $this->relationType,
			'fieldPath' => $this->fieldPath,
			'isDraft' => $this->isDraft,
			'isBroken' => $this->isBroken,
			'brokenReason' => $this->brokenReason,
		];
	}
}
