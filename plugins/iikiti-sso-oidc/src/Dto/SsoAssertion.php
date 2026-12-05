<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Dto;

/**
 * Normalized identity assertion produced by either OIDC or SAML 2.0 verification.
 */
final readonly class SsoAssertion
{
	/**
	 * @param list<string> $groups
	 */
	public function __construct(
		public string $subject,
		public ?string $email,
		public bool $emailVerified,
		public ?string $username,
		public array $groups,
		public bool $idpAssertedMfa,
		public ?int $authTime = null,
	) {
	}
}
