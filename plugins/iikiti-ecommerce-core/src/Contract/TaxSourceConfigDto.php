<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class TaxSourceConfigDto
{
	public function __construct(
		public int $siteId,
		public string $sourceCode,
		public ?string $endpointUrl = null,
		public ?string $etag = null,
		public ?string $lastModifiedHeader = null,
		public ?string $datasetVersion = null,
		public ?string $apiKey = null,
	) {
	}
}
