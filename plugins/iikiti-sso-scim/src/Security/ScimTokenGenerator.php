<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Security;

use iikiti\Extension\SsoScim\Entity\ScimClient;

final readonly class ScimTokenGenerator
{
	/**
	 * Generates a cryptographically random 256-bit SCIM bearer token.
	 *
	 * @return array{plain: string, hash: string, prefix: string}
	 */
	public function generate(): array
	{
		$raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$plain = ScimClient::TOKEN_PREFIX.$raw;

		return [
			'plain' => $plain,
			'hash' => $this->hash($plain),
			'prefix' => substr($plain, 0, 14),
		];
	}

	public function hash(string $plainToken): string
	{
		return hash('sha256', $plainToken);
	}
}
