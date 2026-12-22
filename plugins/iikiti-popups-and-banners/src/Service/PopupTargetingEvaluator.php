<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Service;

/**
 * Evaluates recursive JSONB targeting rules (`all`/`any` combinators, max depth 8)
 * across client-safe signals (`url.path`, `url.query.*`, `referrer`, `locale.*`, `utm.*`,
 * `device.type`) and detects whether server-side evaluation (`user_group`, `ecommerce.*`)
 * is required.
 */
final readonly class PopupTargetingEvaluator
{
	public const int MAX_DEPTH = 8;

	/**
	 * @param array<string, mixed> $rules
	 */
	public function requiresServerEvaluation(array $rules, int $depth = 0): bool
	{
		if ($depth > self::MAX_DEPTH) {
			return true;
		}
		if (isset($rules['all']) && is_array($rules['all'])) {
			foreach ($rules['all'] as $child) {
				if (is_array($child) && $this->requiresServerEvaluation($child, $depth + 1)) {
					return true;
				}
			}

			return false;
		}
		if (isset($rules['any']) && is_array($rules['any'])) {
			foreach ($rules['any'] as $child) {
				if (is_array($child) && $this->requiresServerEvaluation($child, $depth + 1)) {
					return true;
				}
			}

			return false;
		}

		$field = is_string($rules['field'] ?? null) ? $rules['field'] : '';

		return str_starts_with($field, 'user_group') || str_starts_with($field, 'ecommerce.');
	}

	/**
	 * Evaluates only server-side predicates (`user_group`, `ecommerce.*`) while treating
	 * client-only leaf nodes as true, so `GET /_iikiti/popups/render/{slug}` enforces
	 * authorization without falsely rejecting combined `user_group` + `url.path` rules.
	 *
	 * @param array<string, mixed> $rules
	 * @param array<string, mixed> $context
	 */
	public function matchesServerPredicatesOnly(array $rules, array $context, int $depth = 0): bool
	{
		if ($depth > self::MAX_DEPTH) {
			return false;
		}
		if ([] === $rules) {
			return true;
		}

		if (isset($rules['all']) && is_array($rules['all'])) {
			foreach ($rules['all'] as $child) {
				if (!is_array($child) || !$this->matchesServerPredicatesOnly($child, $context, $depth + 1)) {
					return false;
				}
			}

			return true;
		}

		if (isset($rules['any']) && is_array($rules['any'])) {
			if ([] === $rules['any']) {
				return true;
			}
			foreach ($rules['any'] as $child) {
				if (is_array($child) && $this->matchesServerPredicatesOnly($child, $context, $depth + 1)) {
					return true;
				}
			}

			return false;
		}

		$field = is_string($rules['field'] ?? null) ? $rules['field'] : '';
		if ('' === $field) {
			return false;
		}
		if (!str_starts_with($field, 'user_group') && !str_starts_with($field, 'ecommerce.')) {
			return true;
		}

		return $this->compare($this->resolveField($field, $context), is_string($rules['op'] ?? null) ? $rules['op'] : 'eq', $rules['value'] ?? null);
	}

	/**
	 * @param array<string, mixed> $rules
	 * @param array<string, mixed> $context
	 */
	public function matches(array $rules, array $context, int $depth = 0): bool
	{
		if ($depth > self::MAX_DEPTH) {
			return false;
		}
		if ([] === $rules) {
			return true;
		}

		if (isset($rules['all']) && is_array($rules['all'])) {
			foreach ($rules['all'] as $child) {
				if (!is_array($child) || !$this->matches($child, $context, $depth + 1)) {
					return false;
				}
			}

			return true;
		}

		if (isset($rules['any']) && is_array($rules['any'])) {
			if ([] === $rules['any']) {
				return true;
			}
			foreach ($rules['any'] as $child) {
				if (is_array($child) && $this->matches($child, $context, $depth + 1)) {
					return true;
				}
			}

			return false;
		}

		$field = is_string($rules['field'] ?? null) ? $rules['field'] : '';
		$op = is_string($rules['op'] ?? null) ? $rules['op'] : 'eq';
		$expected = $rules['value'] ?? null;

		if ('' === $field) {
			return false;
		}

		$actual = $this->resolveField($field, $context);

		return $this->compare($actual, $op, $expected);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function resolveField(string $field, array $context): mixed
	{
		$blocked = ['__proto__', 'constructor', 'prototype'];
		$current = $context;
		foreach (explode('.', $field) as $segment) {
			if (in_array($segment, $blocked, true) || !is_array($current) || !array_key_exists($segment, $current)) {
				return null;
			}
			$current = $current[$segment];
		}

		return $current;
	}

	private function compare(mixed $actual, string $op, mixed $expected): bool
	{
		if ('exists' === $op) {
			$has = null !== $actual && '' !== $actual && [] !== $actual;

			return false === $expected ? !$has : $has;
		}

		if (is_array($actual)) {
			$actualStrings = array_map(static fn (mixed $v): string => (string) $v, $actual);

			return match ($op) {
				'eq', 'contains' => is_scalar($expected) && in_array((string) $expected, $actualStrings, true),
				'neq' => !is_scalar($expected) || !in_array((string) $expected, $actualStrings, true),
				'in' => is_array($expected) && [] !== array_intersect($actualStrings, array_map(static fn (mixed $v): string => (string) $v, $expected)),
				'not_in' => !is_array($expected) || [] === array_intersect($actualStrings, array_map(static fn (mixed $v): string => (string) $v, $expected)),
				default => false,
			};
		}

		if (is_bool($actual)) {
			$expectedBool = is_bool($expected) ? $expected : filter_var($expected, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);

			return null !== $expectedBool && match ($op) {
				'eq' => $actual === $expectedBool,
				'neq' => $actual !== $expectedBool,
				default => false,
			};
		}

		if (null === $actual) {
			return 'neq' === $op || 'not_in' === $op;
		}

		$actStr = is_scalar($actual) ? strtolower((string) $actual) : '';

		return match ($op) {
			'eq' => is_scalar($expected) && $actStr === strtolower((string) $expected),
			'neq' => !is_scalar($expected) || $actStr !== strtolower((string) $expected),
			'contains' => is_scalar($expected) && '' !== (string) $expected && str_contains($actStr, strtolower((string) $expected)),
			'starts_with' => is_scalar($expected) && str_starts_with($actStr, strtolower((string) $expected)),
			'in' => is_array($expected) && in_array($actStr, array_map(static fn (mixed $v): string => strtolower((string) $v), $expected), true),
			'not_in' => !is_array($expected) || !in_array($actStr, array_map(static fn (mixed $v): string => strtolower((string) $v), $expected), true),
			default => false,
		};
	}
}
