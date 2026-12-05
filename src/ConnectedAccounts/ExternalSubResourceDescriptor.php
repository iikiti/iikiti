<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

final readonly class ExternalSubResourceDescriptor
{
	/**
	 * @param array<string,mixed> $metadata
	 */
	public function __construct(
		public string $subResourceType,
		public string $subResourceId,
		public string $label,
		public array $metadata = [],
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'subResourceType' => $this->subResourceType,
			'subResourceId' => $this->subResourceId,
			'label' => $this->label,
			'metadata' => $this->metadata,
		];
	}
}
