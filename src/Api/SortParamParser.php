<?php

declare(strict_types=1);

namespace iikiti\CMS\Api;

/**
 * Parses multi-column `?sort=colA:asc,colB:desc` query parameters against an explicit allowlist.
 *
 * Unknown or malformed tokens are ignored rather than throwing, and a deterministic tie-breaker
 * can be appended automatically so pagination remains stable across pages.
 */
final class SortParamParser
{
	public const int DEFAULT_MAX_COLUMNS = 5;

	/**
	 * @param array<string, string>                                               $allowlist  map of API field name => SQL/DQL column expression
	 * @param list<array{field: string, column: string, direction: 'ASC'|'DESC'}> $default    fallback sort order when input is empty or yields no valid entries
	 * @param array{field: string, column: string, direction: 'ASC'|'DESC'}|null  $tieBreaker optional deterministic tie-breaker appended if not already present
	 *
	 * @return list<array{field: string, column: string, direction: 'ASC'|'DESC'}>
	 */
	public static function parse(
		mixed $raw,
		array $allowlist,
		array $default,
		?array $tieBreaker = null,
		int $maxColumns = self::DEFAULT_MAX_COLUMNS,
	): array {
		$parsed = [];
		$seen = [];

		if (is_string($raw) && '' !== trim($raw)) {
			foreach (explode(',', $raw) as $token) {
				if (count($parsed) >= $maxColumns) {
					break;
				}
				$token = trim($token);
				if ('' === $token) {
					continue;
				}

				$parts = explode(':', $token, 2);
				$field = trim($parts[0]);
				if ('' === $field || !isset($allowlist[$field]) || isset($seen[$field])) {
					continue;
				}

				$dirRaw = isset($parts[1]) ? strtolower(trim($parts[1])) : 'asc';
				$direction = 'desc' === $dirRaw ? 'DESC' : ('asc' === $dirRaw || '' === $dirRaw ? 'ASC' : null);
				if (null === $direction) {
					continue;
				}

				$seen[$field] = true;
				$parsed[] = [
					'field' => $field,
					'column' => $allowlist[$field],
					'direction' => $direction,
				];
			}
		}

		if ([] === $parsed) {
			$parsed = $default;
			foreach ($parsed as $entry) {
				$seen[$entry['field']] = true;
			}
		}

		if (null !== $tieBreaker && !isset($seen[$tieBreaker['field']])) {
			$parsed[] = $tieBreaker;
		}

		return $parsed;
	}
}
