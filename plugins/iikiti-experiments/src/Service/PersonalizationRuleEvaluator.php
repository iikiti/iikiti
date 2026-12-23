<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use iikiti\Extension\Experiments\Entity\Experiment;

/**
 * Evaluates recursive JSONB personalization/targeting rules (`all`/`any` combinators)
 * against a VisitorContext across `user_group`, `locale`, `utm`, and `ecommerce` dimensions.
 */
final readonly class PersonalizationRuleEvaluator
{
	public const int MAX_DEPTH = 8;

	/**
	 * @param array<string, mixed> $rules
	 */
	public function matches(array $rules, VisitorContext $context, int $depth = 0): bool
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

		$actual = $this->resolveFieldValue($field, $context);

		return $this->compare($actual, $op, $expected);
	}

	/**
	 * Returns true if any variant rule references server-only gated signals (`user_group` or `ecommerce`).
	 */
	public function requiresServerEvaluation(Experiment $experiment): bool
	{
		foreach ($experiment->getVariants() as $variant) {
			if ($this->rulesReferenceServerFields($variant->getRulesJson())) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $rules
	 */
	public function rulesReferenceServerFields(array $rules, int $depth = 0): bool
	{
		if ($depth > self::MAX_DEPTH) {
			return true;
		}
		if (isset($rules['all']) && is_array($rules['all'])) {
			foreach ($rules['all'] as $child) {
				if (is_array($child) && $this->rulesReferenceServerFields($child, $depth + 1)) {
					return true;
				}
			}

			return false;
		}
		if (isset($rules['any']) && is_array($rules['any'])) {
			foreach ($rules['any'] as $child) {
				if (is_array($child) && $this->rulesReferenceServerFields($child, $depth + 1)) {
					return true;
				}
			}

			return false;
		}

		$field = is_string($rules['field'] ?? null) ? $rules['field'] : '';

		return str_starts_with($field, 'user_group') || str_starts_with($field, 'ecommerce.') || str_starts_with($field, 'geo.');
	}

	private function resolveFieldValue(string $field, VisitorContext $context): mixed
	{
		if ('user_group' === $field || 'user_group.id' === $field) {
			return $context->userGroupIds;
		}
		if ('locale' === $field || 'locale.tag' === $field) {
			return strtolower(str_replace('_', '-', $context->locale));
		}
		if ('locale.language' === $field) {
			$parts = explode('-', strtolower(str_replace('_', '-', $context->locale)));

			return $parts[0] ?? '';
		}
		if ('locale.region' === $field) {
			$parts = explode('-', strtolower(str_replace('_', '-', $context->locale)));
			foreach (array_slice($parts, 1) as $subtag) {
				if (1 === preg_match('/^(?:[a-z]{2}|[0-9]{3})$/D', $subtag)) {
					return $subtag;
				}
			}

			return '';
		}
		if (str_starts_with($field, 'utm.')) {
			$key = substr($field, 4);

			return $context->utm[$key] ?? null;
		}
		if (str_starts_with($field, 'ecommerce.')) {
			$key = substr($field, 10);

			return $context->ecommerce[$key] ?? false;
		}
		if (str_starts_with($field, 'geo.')) {
			$geo = $context->geo;
			if (null === $geo || $geo->isEmpty()) {
				return 'geo.is_eu' === $field ? false : null;
			}

			return match ($field) {
				'geo.country' => null !== $geo->country ? strtolower($geo->country) : null,
				'geo.region' => null !== $geo->getRegionKey() ? strtolower($geo->getRegionKey()) : (null !== $geo->region ? strtolower($geo->region) : null),
				'geo.continent' => null !== $geo->continent ? strtolower($geo->continent) : null,
				'geo.is_eu' => $geo->isEu,
				default => null,
			};
		}

		return null;
	}

	private function compare(mixed $actual, string $op, mixed $expected): bool
	{
		if ('exists' === $op) {
			$hasValue = null !== $actual && '' !== $actual && [] !== $actual;

			return false === $expected ? !$hasValue : $hasValue;
		}

		if (is_array($actual)) {
			// Set membership (e.g. userGroupIds)
			$actualInts = array_map(static fn (mixed $v): string => (string) $v, $actual);

			return match ($op) {
				'eq', 'contains' => in_array((string) $expected, $actualInts, true),
				'neq' => !in_array((string) $expected, $actualInts, true),
				'in' => is_array($expected) && [] !== array_intersect($actualInts, array_map(static fn (mixed $v): string => (string) $v, $expected)),
				'not_in' => !is_array($expected) || [] === array_intersect($actualInts, array_map(static fn (mixed $v): string => (string) $v, $expected)),
				default => false,
			};
		}

		if (is_bool($actual)) {
			$expectedBool = is_bool($expected) ? $expected : filter_var($expected, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if (null === $expectedBool) {
				return false;
			}

			return match ($op) {
				'eq' => $actual === $expectedBool,
				'neq' => $actual !== $expectedBool,
				default => false,
			};
		}

		if (is_int($actual) || is_float($actual)) {
			if (!is_numeric($expected)) {
				return false;
			}
			$expNum = (float) $expected;
			$actNum = (float) $actual;

			return match ($op) {
				'eq' => $actNum === $expNum,
				'neq' => $actNum !== $expNum,
				'gte' => $actNum >= $expNum,
				'lte' => $actNum <= $expNum,
				'gt' => $actNum > $expNum,
				'lt' => $actNum < $expNum,
				default => false,
			};
		}

		$actStr = is_string($actual) ? strtolower($actual) : '';
		if (null === $actual) {
			return 'neq' === $op || 'not_in' === $op;
		}

		return match ($op) {
			'eq' => is_scalar($expected) && $actStr === strtolower((string) $expected),
			'neq' => !is_scalar($expected) || $actStr !== strtolower((string) $expected),
			'contains' => is_scalar($expected) && '' !== (string) $expected && str_contains($actStr, strtolower((string) $expected)),
			'in' => is_array($expected) && in_array($actStr, array_map(static fn (mixed $v): string => strtolower((string) $v), $expected), true),
			'not_in' => !is_array($expected) || !in_array($actStr, array_map(static fn (mixed $v): string => strtolower((string) $v), $expected), true),
			default => false,
		};
	}
}
