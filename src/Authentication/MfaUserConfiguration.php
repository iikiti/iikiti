<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication;

/**
 * Read-only view over a user's resolved multi-factor preferences.
 *
 * Preferences from the application, site and user levels are merged before
 * being wrapped, so this object always represents the effective settings.
 */
final class MfaUserConfiguration
{
	public const METHOD_EMAIL = 'email';
	public const METHOD_TOTP = 'totp';
	public const METHOD_BACKUP_CODE = 'backup_code';

	public const KEY_ENABLED = 'enabled';
	public const KEY_METHODS = 'methods';
	public const KEY_TOTP_SECRET = 'totp_secret';
	public const KEY_BACKUP_CODES = 'backup_codes';

	/**
	 * @param array<string,mixed> $preferences
	 * @param array<int,string>   $policyMethods
	 * @param array<int,string>   $enrolledMethods
	 */
	public function __construct(
		private readonly array $preferences,
		private readonly ?bool $requiredByPolicy = null,
		private readonly ?array $policyMethods = null,
		private readonly ?array $enrolledMethods = null,
	) {
	}

	public function isEnabled(): bool
	{
		if (true === $this->requiredByPolicy) {
			return true;
		}

		return true === ($this->preferences[self::KEY_ENABLED] ?? false);
	}

	public function isRequiredByPolicy(): bool
	{
		return true === $this->requiredByPolicy;
	}

	/**
	 * @return array<int,string>
	 */
	public function getPolicyMethods(): array
	{
		return self::normalizeMethodList($this->policyMethods ?? []);
	}

	/**
	 * @return array<int,string>
	 */
	public function getEnrolledMethods(): array
	{
		if (null !== $this->enrolledMethods) {
			return self::normalizeMethodList($this->enrolledMethods);
		}

		return self::normalizeMethodList($this->preferences[self::KEY_METHODS] ?? []);
	}

	/**
	 * @return array<int,string>
	 */
	public function getEnabledMethods(): array
	{
		if (array_key_exists(self::KEY_METHODS, $this->preferences)) {
			return self::normalizeMethodList($this->preferences[self::KEY_METHODS]);
		}

		return array_values(array_unique([
			...$this->getPolicyMethods(),
			...$this->getEnrolledMethods(),
		]));
	}

	/**
	 * @return array<int,string>
	 */
	private static function normalizeMethodList(mixed $methods): array
	{
		if (!is_array($methods)) {
			return [];
		}

		$normalized = [];
		foreach ($methods as $method) {
			if (is_string($method) && '' !== $method) {
				$normalized[] = $method;
			}
		}

		return array_values(array_unique($normalized));
	}

	public function hasMethod(string $method): bool
	{
		return in_array($method, $this->getEnabledMethods(), true);
	}

	public function getTotpSecret(): ?string
	{
		$secret = $this->preferences[self::KEY_TOTP_SECRET] ?? null;

		return is_string($secret) && '' !== $secret ? $secret : null;
	}

	/**
	 * @return array<int,string>
	 */
	public function getBackupCodeHashes(): array
	{
		$codes = $this->preferences[self::KEY_BACKUP_CODES] ?? [];
		if (!is_array($codes)) {
			return [];
		}

		return array_values(array_filter(
			$codes,
			static fn (mixed $code): bool => is_string($code) && '' !== $code
		));
	}
}
