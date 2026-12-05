<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication\Login;

/**
 * Represents an alternative sign-in option rendered on `/login`
 * (for example a Passkey button or an Enterprise SSO IdP button).
 */
final readonly class LoginOption
{
	/**
	 * @param 'webauthn'|'sso'       $kind
	 * @param array<string, string>  $dataAttributes
	 */
	public function __construct(
		public string $id,
		public string $label,
		public string $kind,
		public string $actionUrl,
		public ?string $icon = null,
		public ?string $scriptUrl = null,
		public array $dataAttributes = [],
		public int $priority = 100,
	) {
	}
}
