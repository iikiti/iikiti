<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

/**
 * Deterministic JSON encoding used for revision content hashes: associative
 * keys are sorted recursively so equal content always hashes equally,
 * regardless of key insertion order.
 */
final class CanonicalJson
{
	public static function encode(mixed $value): string
	{
		return json_encode(
			self::normalize($value),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
		);
	}

	public static function hash(mixed $value): string
	{
		return hash('sha256', self::encode($value));
	}

	private static function normalize(mixed $value): mixed
	{
		if (!is_array($value)) {
			return $value;
		}

		$normalized = array_map(self::normalize(...), $value);
		if (!array_is_list($normalized)) {
			ksort($normalized, SORT_STRING);
		}

		return $normalized;
	}
}
