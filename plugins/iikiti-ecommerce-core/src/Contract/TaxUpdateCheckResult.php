<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class TaxUpdateCheckResult
{
	public function __construct(
		public bool $hasUpdate,
		public ?string $remoteVersion = null,
		public ?string $etag = null,
		public ?string $lastModifiedHeader = null,
		public ?string $message = null,
	) {
	}
}
