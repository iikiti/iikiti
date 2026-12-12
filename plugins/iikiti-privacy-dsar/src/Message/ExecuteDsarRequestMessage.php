<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Message;

final readonly class ExecuteDsarRequestMessage
{
	public function __construct(
		public string $requestUuid,
	) {
	}
}
