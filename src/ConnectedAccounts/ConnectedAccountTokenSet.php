<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

final readonly class ConnectedAccountTokenSet
{
	/**
	 * @param list<string>        $scopes
	 * @param array<string,mixed> $metadata
	 */
	public function __construct(
		#[\SensitiveParameter]
		public string $accessToken,
		#[\SensitiveParameter]
		public ?string $refreshToken = null,
		public ?\DateTimeImmutable $expiresAt = null,
		public ?string $externalId = null,
		public ?string $label = null,
		public array $scopes = [],
		public array $metadata = [],
	) {
	}
}
