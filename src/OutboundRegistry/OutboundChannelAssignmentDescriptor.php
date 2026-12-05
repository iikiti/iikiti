<?php

declare(strict_types=1);

namespace iikiti\CMS\OutboundRegistry;

final readonly class OutboundChannelAssignmentDescriptor
{
	public function __construct(
		public int $siteId,
		public string $assignedToType,
		public string $assignedToId,
		public string $assignedToLabel,
		public ?string $assignedToUrl = null,
		public bool $enabled = true,
		public bool $hasOverrides = false,
	) {
	}
}
