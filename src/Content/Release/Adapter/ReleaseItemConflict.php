<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

final readonly class ReleaseItemConflict
{
	public const CODE_LIVE_DIVERGED = 'live_diverged';
	public const CODE_DRAFT_DRIFT = 'draft_drift';
	public const CODE_TARGET_MISSING = 'target_missing';
	public const CODE_ADAPTER_UNAVAILABLE = 'adapter_unavailable';
	public const CODE_VALIDATION_FAILED = 'validation_failed';
	public const CODE_POST_RELEASE_DIVERGED = 'post_release_diverged';

	/**
	 * @param array<string, mixed> $details
	 */
	public function __construct(
		public int $itemId,
		public string $adapterKey,
		public string $targetType,
		public ?int $targetId,
		public string $code,
		public string $message,
		public bool $blocking = true,
		public array $details = [],
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'itemId' => $this->itemId,
			'adapterKey' => $this->adapterKey,
			'targetType' => $this->targetType,
			'targetId' => $this->targetId,
			'code' => $this->code,
			'message' => $this->message,
			'blocking' => $this->blocking,
			'details' => $this->details,
		];
	}
}
