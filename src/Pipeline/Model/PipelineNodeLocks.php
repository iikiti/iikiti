<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineNodeLocks
{
	public function __construct(
		public bool $lockedDelete = false,
		public bool $lockedEdit = false,
		public bool $lockedConnections = false,
		public bool $lockedPosition = false,
	) {
	}

	/** @param array<string, mixed> $data */
	public static function fromArray(array $data): self
	{
		return new self(
			lockedDelete: (bool) ($data['lockedDelete'] ?? $data['locked_delete'] ?? false),
			lockedEdit: (bool) ($data['lockedEdit'] ?? $data['locked_edit'] ?? false),
			lockedConnections: (bool) ($data['lockedConnections'] ?? $data['locked_connections'] ?? false),
			lockedPosition: (bool) ($data['lockedPosition'] ?? $data['locked_position'] ?? false),
		);
	}

	/** @return array{lockedDelete: bool, lockedEdit: bool, lockedConnections: bool, lockedPosition: bool} */
	public function toArray(): array
	{
		return [
			'lockedDelete' => $this->lockedDelete,
			'lockedEdit' => $this->lockedEdit,
			'lockedConnections' => $this->lockedConnections,
			'lockedPosition' => $this->lockedPosition,
		];
	}
}
