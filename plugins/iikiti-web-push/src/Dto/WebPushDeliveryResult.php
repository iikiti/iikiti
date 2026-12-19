<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Dto;

final readonly class WebPushDeliveryResult
{
	public function __construct(
		public string $outcome,
		public ?int $httpStatus,
		public ?string $errorExcerpt = null,
		public ?int $retryAfterSeconds = null,
		public bool $ssrfBlocked = false,
	) {
	}
}
