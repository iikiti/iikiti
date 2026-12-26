<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Merchandising;

use iikiti\CMS\Search\Enum\SearchSynonymType;

/**
 * Single-pass query normalizer, typo rewriter, and bounded synonym expander.
 *
 * Site-specific entries (`siteId > 0`) override global (`siteId = 0`) entries
 * sharing the same normalized `sourceTerm`. All expansions are strictly bounded
 * to prevent PostgreSQL `tsquery` explosion or recursive rewrite loops.
 */
final class SearchQueryRewriter
{
	public const int MAX_TOKEN_GROUPS = 10;
	public const int MAX_GROUP_ALTERNATIVES = 8;
	public const int MAX_SEMANTIC_QUERY_LENGTH = 500;

	/**
	 * @param list<array<string, mixed>> $synonyms Raw synonym definitions ordered by siteId ASC, id ASC
	 *
	 * @return array{
	 *     originalQuery: string,
	 *     effectiveQuery: string,
	 *     queryRewritten: bool,
	 *     appliedRewrites: list<array{from: string, to: string, synonymId: int}>,
	 *     synonymTokenGroups: list<list<string>>,
	 *     semanticQuery: string
	 * }
	 */
	public function rewrite(string $query, array $synonyms, ?string $queryType = null): array
	{
		$originalQuery = trim($query);
		$normalized = $this->normalizeTerm($originalQuery);
		if ('' === $normalized || [] === $synonyms) {
			return [
				'originalQuery' => $originalQuery,
				'effectiveQuery' => $originalQuery,
				'queryRewritten' => false,
				'appliedRewrites' => [],
				'synonymTokenGroups' => [],
				'semanticQuery' => $originalQuery,
			];
		}

		$typoOverrides = [];
		$oneWayMap = [];
		$equivalentGroups = [];

		foreach ($synonyms as $syn) {
			$type = is_string($syn['type'] ?? null) ? $syn['type'] : '';
			$termsRaw = is_array($syn['terms'] ?? null) ? $syn['terms'] : [];
			$terms = [];
			foreach ($termsRaw as $term) {
				if (is_string($term)) {
					$norm = $this->normalizeTerm($term);
					if ('' !== $norm) {
						$terms[] = $norm;
					}
				}
			}
			$terms = array_values(array_unique($terms));
			if ([] === $terms) {
				continue;
			}

			$id = isset($syn['id']) ? (int) $syn['id'] : 0;
			$source = is_string($syn['sourceTerm'] ?? null) ? $this->normalizeTerm($syn['sourceTerm']) : '';

			if (SearchSynonymType::TypoOverride->value === $type && '' !== $source) {
				// Later entries have higher siteId (site overrides global) or newer id.
				$typoOverrides[$source] = ['to' => $terms[0], 'id' => $id];
			} elseif (SearchSynonymType::OneWay->value === $type && '' !== $source) {
				$oneWayMap[$source] = $terms;
			} elseif (SearchSynonymType::Equivalent->value === $type && count($terms) >= 2) {
				$equivalentGroups[] = $terms;
			}
		}

		// 1. Single-pass longest-match-first typo override rewrite.
		$effectiveQuery = $normalized;
		$appliedRewrites = [];
		if ([] !== $typoOverrides) {
			$effectiveQuery = $this->applyTypoOverrides($normalized, $typoOverrides, $appliedRewrites);
		}
		$queryRewritten = [] !== $appliedRewrites && $effectiveQuery !== $normalized;
		if (!$queryRewritten) {
			$effectiveQuery = $originalQuery;
		}

		// 2. Skip token-splitting synonym expansion when websearch operators are present.
		if ('websearch_to_tsquery' === $queryType && $this->hasWebsearchOperators($effectiveQuery)) {
			return [
				'originalQuery' => $originalQuery,
				'effectiveQuery' => $effectiveQuery,
				'queryRewritten' => $queryRewritten,
				'appliedRewrites' => $appliedRewrites,
				'synonymTokenGroups' => [],
				'semanticQuery' => $effectiveQuery,
			];
		}

		$effectiveNormalized = $this->normalizeTerm($effectiveQuery);
		$synonymTokenGroups = [];
		$semanticExtras = [];
		$hasExpansion = false;

		if ([] !== $oneWayMap || [] !== $equivalentGroups) {
			$tokens = array_values(array_filter(explode(' ', $effectiveNormalized), static fn (string $t): bool => '' !== $t));
			$count = count($tokens);
			$idx = 0;

			while ($idx < $count && count($synonymTokenGroups) < self::MAX_TOKEN_GROUPS) {
				// Prefer longest multi-word match for one-way / equivalent triggers.
				$matchedLength = 1;
				$alternatives = [$tokens[$idx]];
				$maxSpan = min(4, $count - $idx);

				for ($span = $maxSpan; $span >= 1; --$span) {
					$phrase = implode(' ', array_slice($tokens, $idx, $span));
					$found = $this->expandPhrase($phrase, $oneWayMap, $equivalentGroups, $semanticExtras);
					if (null !== $found) {
						$matchedLength = $span;
						$alternatives = $found;
						$hasExpansion = true;
						break;
					}
				}

				$synonymTokenGroups[] = array_slice(array_values(array_unique($alternatives)), 0, self::MAX_GROUP_ALTERNATIVES);
				$idx += $matchedLength;
			}
		}

		if (!$hasExpansion) {
			$synonymTokenGroups = [];
		} elseif ($idx < $count) {
			// Preserve trailing tokens unexpanded rather than silently dropping them.
			$remaining = implode(' ', array_slice($tokens, $idx));
			if ('' !== $remaining) {
				$synonymTokenGroups[] = [$remaining];
			}
		}

		$semanticQuery = $effectiveQuery;
		if ([] !== $semanticExtras) {
			$uniqueExtras = array_values(array_unique($semanticExtras));
			$candidate = trim($effectiveQuery.' '.implode(' ', $uniqueExtras));
			$semanticQuery = mb_strlen($candidate) > self::MAX_SEMANTIC_QUERY_LENGTH
				? mb_substr($candidate, 0, self::MAX_SEMANTIC_QUERY_LENGTH)
				: $candidate;
		}

		return [
			'originalQuery' => $originalQuery,
			'effectiveQuery' => $effectiveQuery,
			'queryRewritten' => $queryRewritten,
			'appliedRewrites' => $appliedRewrites,
			'synonymTokenGroups' => $synonymTokenGroups,
			'semanticQuery' => $semanticQuery,
		];
	}

	public function normalizeTerm(string $term): string
	{
		$lower = mb_strtolower(trim($term));
		$collapsed = preg_replace('/\s+/u', ' ', $lower);

		return is_string($collapsed) ? $collapsed : $lower;
	}

	/**
	 * @param array<string, array{to: string, id: int}>              $overrides
	 * @param list<array{from: string, to: string, synonymId: int}>  $applied
	 */
	private function applyTypoOverrides(string $normalized, array $overrides, array &$applied): string
	{
		$sources = array_keys($overrides);
		usort($sources, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

		$seen = [];
		$current = $normalized;
		// Chunk alternations so large override tables never exceed PCRE limits.
		foreach (array_chunk($sources, 200) as $chunk) {
			$quoted = array_map(static fn (string $s): string => preg_quote($s, '/'), $chunk);
			$pattern = '/(?<![\p{L}\p{N}_])(?:'.implode('|', $quoted).')(?![\p{L}\p{N}_])/iu';

			$result = @preg_replace_callback(
				$pattern,
				static function (array $matches) use ($overrides, &$applied, &$seen): string {
					$matched = mb_strtolower($matches[0]);
					if (!isset($overrides[$matched])) {
						return $matches[0];
					}
					$entry = $overrides[$matched];
					if (!isset($seen[$matched])) {
						$seen[$matched] = true;
						$applied[] = [
							'from' => $matched,
							'to' => $entry['to'],
							'synonymId' => $entry['id'],
						];
					}

					return $entry['to'];
				},
				$current,
			);

			if (is_string($result)) {
				$current = $this->normalizeTerm($result);
			}
		}

		return $current;
	}

	/**
	 * @param array<string, list<string>> $oneWayMap
	 * @param list<list<string>>          $equivalentGroups
	 * @param list<string>                $semanticExtras
	 *
	 * @return list<string>|null
	 */
	private function expandPhrase(
		string $phrase,
		array $oneWayMap,
		array $equivalentGroups,
		array &$semanticExtras,
	): ?array {
		$alternatives = [];
		$matched = false;

		if (isset($oneWayMap[$phrase])) {
			$matched = true;
			$alternatives[] = $phrase;
			foreach ($oneWayMap[$phrase] as $target) {
				$alternatives[] = $target;
				$semanticExtras[] = $target;
			}
		}

		foreach ($equivalentGroups as $group) {
			if (in_array($phrase, $group, true)) {
				$matched = true;
				if ([] === $alternatives) {
					$alternatives[] = $phrase;
				}
				foreach ($group as $member) {
					$alternatives[] = $member;
				}
			}
		}

		if (!$matched) {
			return null;
		}

		return array_slice(array_values(array_unique($alternatives)), 0, self::MAX_GROUP_ALTERNATIVES);
	}

	private function hasWebsearchOperators(string $query): bool
	{
		return str_contains($query, '"')
			|| str_contains($query, ' -')
			|| str_starts_with($query, '-')
			|| 1 === preg_match('/\bOR\b/', $query);
	}
}
