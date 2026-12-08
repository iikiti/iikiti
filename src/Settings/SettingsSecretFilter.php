<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Settings\Schema\SettingsSchema;

/**
 * Central secret/sensitive field boundary for the Unified Settings Platform.
 *
 * Ensures raw secret values never enter `settings_revisions`, diffs, audit logs,
 * or Yjs WebSocket payloads, and preserves existing live secrets across saves
 * and revision rollbacks without ever double-encrypting them.
 */
final readonly class SettingsSecretFilter
{
	public const REDACTED_KEY = '__redacted';

	/**
	 * Replaces sensitive values with a deterministic redacted marker for
	 * API reads, revision snapshots, diffs, and audit logs.
	 *
	 * @param array<string,mixed> $values
	 *
	 * @return array<string,mixed>
	 */
	public function redactForSnapshot(SettingsSchema $schema, array $values): array
	{
		$redacted = $values;
		foreach ($schema->fields as $field) {
			if (!$field->sensitive) {
				continue;
			}
			$live = $values[$field->key] ?? null;
			$configured = is_array($live) && true === ($live[self::REDACTED_KEY] ?? null) ?
				(bool) ($live['configured'] ?? false) :
				(null !== $live && '' !== $live);

			$redacted[$field->key] = [
				self::REDACTED_KEY => true,
				'configured' => $configured,
			];
		}

		return $redacted;
	}

	/**
	 * Strips sensitive keys completely before broadcasting to Yjs collaboration.
	 *
	 * @param array<string,mixed> $values
	 *
	 * @return array<string,mixed>
	 */
	public function stripForCollab(SettingsSchema $schema, array $values): array
	{
		$out = $values;
		foreach ($schema->fields as $field) {
			if ($field->sensitive) {
				unset($out[$field->key]);
			}
		}

		return $out;
	}

	/**
	 * Merges incoming values with current live values while preserving existing
	 * sensitive fields unless explicitly rotated or listed in `$clearSecrets`.
	 *
	 * Preserved values are kept verbatim (no re-encryption) so already-encrypted
	 * storage values are never double-encrypted.
	 *
	 * @param array<string,mixed> $incoming
	 * @param array<string,mixed> $currentLive
	 * @param list<string>        $clearSecrets
	 *
	 * @return array{merged: array<string,mixed>, rotatedKeys: list<string>, clearedKeys: list<string>}
	 */
	public function mergePreservingSecrets(
		SettingsSchema $schema,
		array $incoming,
		array $currentLive,
		array $clearSecrets = [],
	): array {
		$merged = $incoming;
		$rotatedKeys = [];
		$clearedKeys = [];

		foreach ($schema->fields as $field) {
			if (!$field->sensitive) {
				continue;
			}
			$key = $field->key;
			if (in_array($key, $clearSecrets, true)) {
				$merged[$key] = null;
				$clearedKeys[] = $key;
				continue;
			}

			$raw = $incoming[$key] ?? null;
			$isRedactedMarker = is_array($raw) && true === ($raw[self::REDACTED_KEY] ?? null);
			$isPlaceholder = is_string($raw) && ('' === trim($raw) || '********' === trim($raw));

			if (!array_key_exists($key, $incoming) || null === $raw || $isRedactedMarker || $isPlaceholder) {
				// Preserve live secret verbatim without re-encrypting.
				if (array_key_exists($key, $currentLive)) {
					$merged[$key] = $currentLive[$key];
				} else {
					$merged[$key] = null;
				}
				continue;
			}

			// Explicit new secret value supplied by caller.
			$merged[$key] = $raw;
			$rotatedKeys[] = $key;
		}

		return [
			'merged' => $merged,
			'rotatedKeys' => $rotatedKeys,
			'clearedKeys' => $clearedKeys,
		];
	}
}
