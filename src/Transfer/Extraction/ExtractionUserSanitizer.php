<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Extraction;

use iikiti\CMS\Transfer\SiteTransferCatalog;

/**
 * Strict allowlist sanitizer for extracted user records: preserves profile
 * metadata and password hash, recursively strips sensitive keys inside
 * `properties`, drops all unknown/auth/session fields, and flags every user
 * for MFA re-enrollment on the new standalone application.
 */
final class ExtractionUserSanitizer
{
	/** @var list<string> */
	private const ALLOWED_KEYS = [
		'id',
		'uuid',
		'username',
		'email',
		'display_name',
		'first_name',
		'last_name',
		'locale',
		'timezone',
		'roles',
		'groups',
		'password_hash',
		'enabled',
		'created_at',
		'properties',
	];

	/** @var list<string> */
	private const FORBIDDEN_KEYS = [
		'mfa_secret',
		'totp_secret',
		'mfa_backup_codes',
		'backup_codes',
		'webauthn_credentials',
		'passkeys',
		'api_tokens',
		'api_token',
		'sessions',
		'session_token',
		'remember_token',
		'connected_account_tokens',
		'oauth_access_token',
		'oauth_refresh_token',
		'password_reset_token',
	];

	/**
	 * @param array<string, mixed> $userRecord
	 *
	 * @return array<string, mixed>
	 */
	public static function sanitize(array $userRecord): array
	{
		$clean = [];
		foreach ($userRecord as $key => $value) {
			$lower = strtolower($key);
			if (!in_array($lower, self::ALLOWED_KEYS, true)) {
				continue;
			}
			if ('properties' === $lower && is_array($value)) {
				$clean[$key] = self::scrubNested($value);
				continue;
			}
			$clean[$key] = $value;
		}
		$clean['requires_mfa_reenrollment'] = true;

		return $clean;
	}

	/** @param array<array-key, mixed> $userRecord */
	public static function assertNoLeakedAuthArtifacts(array $userRecord): void
	{
		foreach ($userRecord as $key => $value) {
			if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
				throw new \LogicException(sprintf('Extracted user record leaked forbidden auth artifact "%s".', $key));
			}
			if (is_array($value)) {
				self::assertNoLeakedAuthArtifacts($value);
			}
		}
	}

	/**
	 * @param array<array-key, mixed> $data
	 *
	 * @return array<array-key, mixed>
	 */
	private static function scrubNested(array $data): array
	{
		$scrubbed = [];
		foreach ($data as $key => $value) {
			if (is_string($key) && (in_array(strtolower($key), self::FORBIDDEN_KEYS, true) || SiteTransferCatalog::isSensitiveName($key))) {
				continue;
			}
			$scrubbed[$key] = is_array($value) ? self::scrubNested($value) : $value;
		}

		return $scrubbed;
	}
}
