<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

use iikiti\CMS\Transfer\SiteTransferCatalog;

/**
 * Strips sensitive keys / replaces secret values with `{secretRef: "<name>"}`
 * placeholders and provides a fail-closed assertion used by codecs and tests.
 */
final class SecretSanitizer
{
	/**
	 * Recursively replaces sensitive property/nested keys with `{secretRef: "<name>"}`
	 * placeholders so raw secret values never enter normalized payloads.
	 *
	 * @param array<array-key, mixed> $properties
	 *
	 * @return array{sanitized: array<array-key, mixed>, secretRefs: list<string>}
	 */
	public static function sanitizeProperties(array $properties, string $path = ''): array
	{
		$sanitized = [];
		$secretRefs = [];

		foreach ($properties as $name => $value) {
			$currentPath = '' === $path ? (string) $name : $path.'.'.$name;
			if (is_string($name) && SiteTransferCatalog::isSensitiveName($name)) {
				$secretRefs[] = $currentPath;
				$sanitized[$name] = ['secretRef' => $name];
				continue;
			}
			if (is_array($value)) {
				$nested = self::sanitizeProperties($value, $currentPath);
				$sanitized[$name] = $nested['sanitized'];
				foreach ($nested['secretRefs'] as $ref) {
					$secretRefs[] = $ref;
				}
				continue;
			}
			$sanitized[$name] = $value;
		}

		return ['sanitized' => $sanitized, 'secretRefs' => array_values(array_unique($secretRefs))];
	}

	/**
	 * Throws if any non-placeholder key in `$payload` looks like a secret or
	 * credential name.
	 *
	 * @param array<array-key, mixed> $payload
	 */
	public static function assertNoRawSecrets(array $payload, string $path = ''): void
	{
		foreach ($payload as $key => $value) {
			$currentPath = '' === $path ? (string) $key : $path.'.'.$key;
			if (is_string($key) && SiteTransferCatalog::isSensitiveName($key)) {
				$isPlaceholder = is_array($value) &&
					1 === count($value) &&
					isset($value['secretRef']) &&
					is_string($value['secretRef']);
				if (!$isPlaceholder && null !== $value) {
					throw new \LogicException(sprintf('Secret or credential value detected at "%s" in normalized config payload.', $currentPath));
				}
			} elseif (is_array($value)) {
				self::assertNoRawSecrets($value, $currentPath);
			}
		}
	}
}
