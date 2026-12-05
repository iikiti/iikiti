<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

/**
 * Shared conditional logic evaluator for Confirmations, Notifications, Webhooks,
 * and Integrations. Supports dot-notation composite fields and `_attribution.*`.
 */
final readonly class FormConditionEvaluator
{
	public const MAX_REGEX_LENGTH = 128;

	/**
	 * Validates condition rules on save (Admin API) so invalid PCRE patterns fail fast with 422.
	 *
	 * @param array<string,mixed> $conditions
	 *
	 * @return list<string> Validation errors (empty if valid)
	 */
	public function validateConditions(array $conditions): array
	{
		$rules = $conditions['rules'] ?? [];
		if (!is_array($rules)) {
			return ['Conditions rules must be an array.'];
		}
		$errors = [];
		foreach ($rules as $idx => $rule) {
			if (!is_array($rule)) {
				$errors[] = sprintf('Condition rule #%d must be an object.', $idx);
				continue;
			}
			$op = is_string($rule['operator'] ?? null) ? $rule['operator'] : 'equals';
			if ('regex' === $op) {
				$pattern = is_string($rule['value'] ?? null) ? $rule['value'] : '';
				if ('' === $pattern || strlen($pattern) > self::MAX_REGEX_LENGTH) {
					$errors[] = sprintf('Condition rule #%d regex must be 1–%d characters.', $idx, self::MAX_REGEX_LENGTH);
					continue;
				}
				if (false === @preg_match('/'.$pattern.'/u', '')) {
					$errors[] = sprintf('Condition rule #%d contains an invalid regular expression.', $idx);
				}
			}
		}

		return $errors;
	}

	/**
	 * @param array<string,mixed> $conditions
	 * @param array<string,mixed> $contextPayload
	 */
	public function matches(array $conditions, array $contextPayload): bool
	{
		$rules = $conditions['rules'] ?? [];
		if (!is_array($rules) || [] === $rules) {
			return true;
		}
		$logic = 'any' === ($conditions['logic'] ?? 'all') ? 'any' : 'all';

		foreach ($rules as $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$matched = $this->evaluateRule($rule, $contextPayload);
			if ('any' === $logic && $matched) {
				return true;
			}
			if ('all' === $logic && !$matched) {
				return false;
			}
		}

		return 'all' === $logic;
	}

	/**
	 * @param array<string,mixed> $rule
	 * @param array<string,mixed> $payload
	 */
	private function evaluateRule(array $rule, array $payload): bool
	{
		$field = is_string($rule['field'] ?? null) ? trim($rule['field']) : '';
		if ('' === $field) {
			return true;
		}
		$op = is_string($rule['operator'] ?? null) ? $rule['operator'] : 'equals';
		$expected = $rule['value'] ?? null;
		$actual = $this->extractDotValue($payload, $field);
		$actualStr = is_scalar($actual) ? (string) $actual : (is_array($actual) ? implode(',', array_map('strval', $actual)) : '');
		$expectedStr = is_scalar($expected) ? (string) $expected : '';

		return match ($op) {
			'equals' => strtolower(trim($actualStr)) === strtolower(trim($expectedStr)),
			'not_equals' => strtolower(trim($actualStr)) !== strtolower(trim($expectedStr)),
			'contains' => '' !== $expectedStr && str_contains(strtolower($actualStr), strtolower($expectedStr)),
			'not_contains' => '' === $expectedStr || !str_contains(strtolower($actualStr), strtolower($expectedStr)),
			'starts_with' => '' !== $expectedStr && str_starts_with(strtolower($actualStr), strtolower($expectedStr)),
			'ends_with' => '' !== $expectedStr && str_ends_with(strtolower($actualStr), strtolower($expectedStr)),
			'greater_than' => is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected,
			'less_than' => is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected,
			'is_empty' => null === $actual || '' === trim($actualStr) || [] === $actual,
			'is_not_empty' => null !== $actual && '' !== trim($actualStr) && [] !== $actual,
			'in' => is_array($expected) && in_array($actualStr, array_map('strval', $expected), true),
			'not_in' => !is_array($expected) || !in_array($actualStr, array_map('strval', $expected), true),
			'regex' => $this->matchesRegex($actualStr, $expectedStr),
			default => false,
		};
	}

	private function matchesRegex(string $actualStr, string $pattern): bool
	{
		if ('' === $pattern || strlen($pattern) > self::MAX_REGEX_LENGTH) {
			return false;
		}
		if (1 === preg_match('/\\\\[1-9]|(\([^)]*[+*][^)]*\))[+*?]|\{[0-9]+,[0-9]*\}\s*[+*]/', $pattern)) {
			return false;
		}
		$subject = mb_substr($actualStr, 0, 1024);
		$escaped = str_replace('/', '\/', $pattern);
		$prevLimit = ini_get('pcre.backtrack_limit');
		ini_set('pcre.backtrack_limit', '10000');
		try {
			return 1 === @preg_match('/'.$escaped.'/u', $subject);
		} finally {
			if (false !== $prevLimit) {
				ini_set('pcre.backtrack_limit', $prevLimit);
			}
		}
	}

	/** @param array<string,mixed> $payload */
	private function extractDotValue(array $payload, string $path): mixed
	{
		$current = $payload;
		foreach (explode('.', $path) as $seg) {
			if (!is_array($current) || !array_key_exists($seg, $current)) {
				return null;
			}
			$current = $current[$seg];
		}

		return $current;
	}
}
