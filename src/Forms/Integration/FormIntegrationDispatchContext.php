<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Integration;

final readonly class FormIntegrationDispatchContext
{
	/**
	 * @param array<string,mixed>  $payload
	 * @param array<string,mixed>  $config
	 * @param array<string,string> $fieldMapping
	 * @param array<string,mixed>  $metadata
	 */
	public function __construct(
		public int $siteId,
		public int $formId,
		public string $formSlug,
		public ?int $submissionId,
		public string $triggerEvent,
		public array $payload,
		public array $config,
		public array $fieldMapping,
		public ?int $connectedAccountId = null,
		public array $metadata = [],
	) {
	}
}
