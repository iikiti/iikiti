<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Declares a cookie set by a plugin or core feature for consent enforcement and auditing.
 */
final readonly class CookieDeclaration
{
	public function __construct(
		public string $namePattern,
		public string $category,
		public string $purpose,
		public ?string $serviceKey = null,
		public string $duration = 'session',
		public bool $httpOnly = false,
		public ?string $sameSite = 'Lax',
	) {
	}

	public function matches(string $cookieName): bool
	{
		if ($this->namePattern === $cookieName) {
			return true;
		}

		if (str_contains($this->namePattern, '*')) {
			$regex = '/^'.str_replace('\*', '.*', preg_quote($this->namePattern, '/')).'$/D';

			return 1 === preg_match($regex, $cookieName);
		}

		return false;
	}
}
