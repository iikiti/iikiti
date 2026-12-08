<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

final readonly class NormalizedReleaseItem
{
	/**
	 * @param array<string, mixed>|null $stagedPayload
	 */
	public function __construct(
		public string $adapterKey,
		public string $targetType,
		public ?int $targetId,
		public string $operation,
		public ?array $stagedPayload = null,
		public ?int $pinnedRevisionNumber = null,
		public int $sortOrder = 100,
	) {
	}
}
