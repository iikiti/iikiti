<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

/**
 * Strict, zero-eval validator for coupon AND/OR restriction expression ASTs.
 */
final class CouponRestrictionExpressionValidator
{
	public const MAX_DEPTH = 4;
	public const MAX_NODES = 50;
	public const MAX_VALUES_PER_LEAF = 100;
	public const MAX_VALUE_LENGTH = 128;

	/** @var array<string, list<string>> */
	private const ALLOWED_FIELD_OPERATORS = [
		'user_group' => ['equals', 'in'],
		'account_type' => ['equals', 'in'],
		'user' => ['equals', 'in'],
		'email' => ['equals', 'in', 'domain_equals'],
		'phone' => ['equals', 'in', 'prefix', 'suffix'],
		'cart_subtotal' => ['gte', 'lte'],
		'item_quantity' => ['gte', 'lte'],
		'product' => ['equals', 'in'],
		'taxonomy_term' => ['equals', 'in'],
		'first_order' => ['equals'],
	];

	private const IDENTITY_FIELDS = ['user_group', 'account_type', 'user', 'email', 'phone', 'first_order'];

	/**
	 * Validates an AST and returns redacted structural counts for audit logging.
	 *
	 * @param array<string, mixed> $ast
	 *
	 * @return array{nodeCount: int, identityLeafCount: int, hasIdentityLeaf: bool}
	 */
	public function validate(array $ast): array
	{
		$nodeCount = 0;
		$identityLeafCount = 0;
		$this->validateNode($ast, 1, $nodeCount, $identityLeafCount);

		return [
			'nodeCount' => $nodeCount,
			'identityLeafCount' => $identityLeafCount,
			'hasIdentityLeaf' => $identityLeafCount > 0,
		];
	}

	/**
	 * @param array<string, mixed> $node
	 */
	private function validateNode(array $node, int $depth, int &$nodeCount, int &$identityLeafCount): void
	{
		if ($depth > self::MAX_DEPTH) {
			throw new \InvalidArgumentException(sprintf('Restriction expression exceeds maximum depth of %d.', self::MAX_DEPTH));
		}
		++$nodeCount;
		if ($nodeCount > self::MAX_NODES) {
			throw new \InvalidArgumentException(sprintf('Restriction expression exceeds maximum node count of %d.', self::MAX_NODES));
		}

		$type = $node['type'] ?? null;
		if ('group' === $type) {
			$operator = $node['operator'] ?? null;
			if (!in_array($operator, ['AND', 'OR'], true)) {
				throw new \InvalidArgumentException('Group node operator must be "AND" or "OR".');
			}
			$children = $node['children'] ?? null;
			if (!is_array($children) || [] === $children) {
				throw new \InvalidArgumentException('Group node must contain at least one child.');
			}
			foreach ($children as $child) {
				if (!is_array($child)) {
					throw new \InvalidArgumentException('Group child must be an object.');
				}
				/** @var array<string, mixed> $child */
				$this->validateNode($child, $depth + 1, $nodeCount, $identityLeafCount);
			}

			return;
		}

		if ('condition' === $type) {
			$field = $node['field'] ?? null;
			$operator = $node['operator'] ?? null;
			if (!is_string($field) || !isset(self::ALLOWED_FIELD_OPERATORS[$field])) {
				throw new \InvalidArgumentException(sprintf('Unsupported restriction field "%s".', is_scalar($field) ? (string) $field : 'invalid'));
			}
			if (!is_string($operator) || !in_array($operator, self::ALLOWED_FIELD_OPERATORS[$field], true)) {
				throw new \InvalidArgumentException(sprintf('Operator "%s" is not allowed for field "%s".', is_scalar($operator) ? (string) $operator : 'invalid', $field));
			}
			if (!array_key_exists('value', $node)) {
				throw new \InvalidArgumentException(sprintf('Condition node for "%s" must specify a value.', $field));
			}

			$this->validateValue($field, $operator, $node['value']);

			if (in_array($field, self::IDENTITY_FIELDS, true)) {
				++$identityLeafCount;
			}

			return;
		}

		throw new \InvalidArgumentException('Restriction node type must be "group" or "condition".');
	}

	private function validateValue(string $field, string $operator, mixed $value): void
	{
		if ('first_order' === $field) {
			if (!is_bool($value)) {
				throw new \InvalidArgumentException('first_order value must be a boolean.');
			}

			return;
		}

		if (in_array($field, ['cart_subtotal', 'item_quantity'], true)) {
			if (!is_int($value) || $value < 0) {
				throw new \InvalidArgumentException(sprintf('%s value must be a non-negative integer.', $field));
			}

			return;
		}

		if ('in' === $operator) {
			if (!is_array($value) || [] === $value || count($value) > self::MAX_VALUES_PER_LEAF) {
				throw new \InvalidArgumentException(sprintf('List value for "%s" must have between 1 and %d items.', $field, self::MAX_VALUES_PER_LEAF));
			}
			foreach ($value as $item) {
				$this->validateScalarItem($field, $item);
			}

			return;
		}

		$this->validateScalarItem($field, $value);
	}

	private function validateScalarItem(string $field, mixed $item): void
	{
		if (in_array($field, ['user_group', 'account_type', 'user', 'product', 'taxonomy_term'], true)) {
			if (!is_int($item) || $item <= 0) {
				throw new \InvalidArgumentException(sprintf('%s value must be a positive integer ID.', $field));
			}

			return;
		}

		if (!is_string($item) || '' === trim($item) || strlen($item) > self::MAX_VALUE_LENGTH) {
			throw new \InvalidArgumentException(sprintf('%s value must be a non-empty string up to %d characters.', $field, self::MAX_VALUE_LENGTH));
		}
	}
}
