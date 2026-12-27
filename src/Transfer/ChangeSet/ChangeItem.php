<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\ChangeSet;

use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;

final readonly class ChangeItem
{
	public function __construct(
		public ChangeAction $action,
		public ConfigRef $ref,
		public ?ConfigItem $sourceItem = null,
		public ?ConfigItem $targetItem = null,
		public ?string $baseSourceHash = null,
		public ?string $baseTargetHash = null,
		public bool $breaking = false,
		public bool $destructive = false,
		public string $reason = '',
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'action' => $this->action->value,
			'type' => $this->ref->type,
			'key' => $this->ref->key,
			'siteKey' => $this->ref->siteKey,
			'sourceHash' => $this->sourceItem?->hash,
			'targetHash' => $this->targetItem?->hash,
			'baseSourceHash' => $this->baseSourceHash,
			'baseTargetHash' => $this->baseTargetHash,
			'breaking' => $this->breaking,
			'destructive' => $this->destructive,
			'reason' => $this->reason,
		];
	}
}
