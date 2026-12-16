<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Security;

/**
 * Safe, zero-eval structured AST condition evaluator for Pipeline conditions and gates.
 */
final class PipelineConditionEvaluator
{
	private const MAX_REGEX_LENGTH = 256;

	/**
	 * @param array<string, mixed> $rule
	 * @param array<string, mixed> $data
	 */
	public function evaluate(array $rule, array $data): bool
	{
		if (isset($rule['and']) && is_array($rule['and'])) {
			foreach ($rule['and'] as $sub) {
				if (!is_array($sub) || !$this->evaluate($sub, $data)) {
					return false;
				}
			}

			return true;
		}

		if (isset($rule['or']) && is_array($rule['or'])) {
			foreach ($rule['or'] as $sub) {
				if (is_array($sub) && $this->evaluate($sub, $data)) {
					return true;
				}
			}

			return false;
		}

		if (isset($rule['not']) && is_array($rule['not'])) {
			return !$this->evaluate($rule['not'], $data);
		}

		$field = is_string($rule['field'] ?? null) ? $rule['field'] : '';
		$op = is_string($rule['operator'] ?? $rule['op'] ?? null) ? (string) ($rule['operator'] ?? $rule['op']) : 'equals';
		$expected = $rule['value'] ?? null;
		$actual = '' !== $field ? $this->resolvePath($data, $field) : ($data['value'] ?? null);

		return match ($op) {
			'equals', 'eq' => $actual === $expected,
			'strict_equals' => $actual === $expected,
			'not_equals', 'neq' => $actual !== $expected,
			'gt' => is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected,
			'gte' => is_numeric($actual) && is_numeric($expected) && (float) $actual >= (float) $expected,
			'lt' => is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected,
			'lte' => is_numeric($actual) && is_numeric($expected) && (float) $actual <= (float) $expected,
			'contains' => is_string($actual) && is_string($expected) && str_contains($actual, $expected),
			'not_contains' => is_string($actual) && is_string($expected) && !str_contains($actual, $expected),
			'in' => is_array($expected) && in_array($actual, $expected, true),
			'not_in' => is_array($expected) && !in_array($actual, $expected, true),
			'is_empty' => null === $actual || '' === $actual || [] === $actual,
			'is_not_empty' => null !== $actual && '' !== $actual && [] !== $actual,
			'regex' => $this->safeRegexMatch($actual, $expected),
			default => false,
		};
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function resolvePath(array $data, string $path): mixed
	{
		$segments = explode('.', $path);
		$current = $data;
		foreach ($segments as $segment) {
			if (!is_array($current) || !array_key_exists($segment, $current)) {
				return null;
			}
			$current = $current[$segment];
		}

		return $current;
	}

	private function safeRegexMatch(mixed $actual, mixed $pattern): bool
	{
		if (!is_string($actual) || !is_string($pattern) || '' === $pattern || strlen($pattern) > self::MAX_REGEX_LENGTH) {
			return false;
		}

		$delimited = '/' . str_replace('/', '\/', $pattern) . '/u';
		$prevLimit = ini_get('pcre.backtrack_limit');
		ini_set('pcre.backtrack_limit', '10000');
		try {
			$matched = @preg_match($delimited, $actual);

			return 1 === $matched;
		} finally {
			if (false !== $prevLimit) {
				ini_set('pcre.backtrack_limit', $prevLimit);
			}
		}
	}
}
