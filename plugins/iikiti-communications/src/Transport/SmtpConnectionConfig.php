<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

/**
 * Immutable connection settings for SmtpTransportProvider::sendWithConfig().
 */
final readonly class SmtpConnectionConfig
{
	public function __construct(
		public string $host,
		public int $port = 587,
		public string $encryption = 'starttls',
		public string $authMode = 'auto',
		public ?string $username = null,
		#[\SensitiveParameter]
		public ?string $password = null,
		public ?string $localDomain = null,
	) {
	}
}
