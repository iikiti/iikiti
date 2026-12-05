<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

final readonly class ExternalResourceDescriptor
{
	/**
	 * @param array<string,mixed> $metadata
	 */
	public function __construct(
		public string $resourceType,
		public string $resourceId,
		public string $label,
		public array $metadata = [],
		public bool $supportsHeadTag = false,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'resourceType' => $this->resourceType,
			'resourceId' => $this->resourceId,
			'label' => $this->label,
			'metadata' => $this->metadata,
			'supportsHeadTag' => $this->supportsHeadTag,
		];
	}
}
