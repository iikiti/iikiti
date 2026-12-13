<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

final readonly class ConnectorTestResult
{
	public function __construct(
		public bool $ok,
		public string $message,
		public ?int $httpStatus = null,
	) {
	}
}
