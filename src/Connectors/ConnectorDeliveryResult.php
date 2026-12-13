<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

final readonly class ConnectorDeliveryResult
{
	public function __construct(
		public bool $success,
		public ?int $httpStatus = null,
		public ?string $externalId = null,
		public ?string $error = null,
		public bool $retryable = false,
	) {
	}
}
