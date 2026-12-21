<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use iikiti\Extension\EcommercePromotions\Entity\CouponCode;

/**
 * Evaluates top-level coupon constraints and nested AND/OR restriction expressions.
 */
final class CouponEligibilityEvaluator
{
	public function __construct(
		private readonly CouponRestrictionExpressionValidator $validator,
		private readonly CouponPatternMatcher $patternMatcher,
	) {
	}

	public function isEligible(CouponCode $coupon, CouponEvaluationContext $context): bool
	{
		if ($coupon->getSiteId() !== $context->siteId || !$coupon->isEnabled()) {
			return false;
		}

		$now = $context->now ?? new \DateTimeImmutable();
		if (null !== $coupon->getStartsAt() && $now < $coupon->getStartsAt()) {
			return false;
		}
		if (null !== $coupon->getExpiresAt() && $now > $coupon->getExpiresAt()) {
			return false;
		}
		if (null !== $coupon->getMaxUses() && $coupon->getUsedCount() >= $coupon->getMaxUses()) {
			return false;
		}
		if (null !== $coupon->getMaxUsesPerCustomer() && $context->customerRedemptionCount >= $coupon->getMaxUsesPerCustomer()) {
			return false;
		}

		$ast = $coupon->getRestrictionExpressionJson();
		if (null === $ast) {
			return true;
		}

		try {
			$stats = $this->validator->validate($ast);
		} catch (\InvalidArgumentException) {
			// Fail closed on malformed AST.
			return false;
		}

		if ($stats['hasIdentityLeaf'] && $coupon->isRequireAuthenticatedIdentity() && !$context->isAuthenticated) {
			return false;
		}

		return $this->evaluateNode($ast, $context);
	}

	/**
	 * @param array<string, mixed> $node
	 */
	private function evaluateNode(array $node, CouponEvaluationContext $context): bool
	{
		$type = $node['type'] ?? null;
		if ('group' === $type) {
			$operator = $node['operator'] ?? null;
			$children = $node['children'] ?? null;
			if (!is_array($children) || [] === $children) {
				return false;
			}

			if ('AND' === $operator) {
				foreach ($children as $child) {
					if (!is_array($child)) {
						return false;
					}
					/** @var array<string, mixed> $child */
					if (!$this->evaluateNode($child, $context)) {
						return false;
					}
				}

				return true;
			}

			if ('OR' === $operator) {
				foreach ($children as $child) {
					if (!is_array($child)) {
						continue;
					}
					/** @var array<string, mixed> $child */
					if ($this->evaluateNode($child, $context)) {
						return true;
					}
				}

				return false;
			}

			return false;
		}

		if ('condition' === $type) {
			return $this->evaluateCondition($node, $context);
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $node
	 */
	private function evaluateCondition(array $node, CouponEvaluationContext $context): bool
	{
		$field = (string) ($node['field'] ?? '');
		$operator = (string) ($node['operator'] ?? '');
		$value = $node['value'] ?? null;

		return match ($field) {
			'user_group' => $this->matchIntSet($context->userGroupIds, $operator, $value),
			'account_type' => null !== $context->accountTypeId && $this->matchIntScalar($context->accountTypeId, $operator, $value),
			'user' => null !== $context->userId && $this->matchIntScalar($context->userId, $operator, $value),
			'email' => null !== $context->email && $this->matchEmail($context->email, $operator, $value),
			'phone' => null !== $context->phone && $this->matchPhone($context->phone, $operator, $value),
			'cart_subtotal' => is_int($value) && ('gte' === $operator ? $context->cartSubtotalMinor >= $value : $context->cartSubtotalMinor <= $value),
			'item_quantity' => is_int($value) && ('gte' === $operator ? $context->totalItemQuantity >= $value : $context->totalItemQuantity <= $value),
			'product' => $this->matchIntSet($context->productIds, $operator, $value),
			'taxonomy_term' => $this->matchIntSet($context->taxonomyTermIds, $operator, $value),
			'first_order' => is_bool($value) && null !== $context->isFirstOrder && $context->isFirstOrder === $value,
			default => false,
		};
	}

	/**
	 * @param list<int> $actualIds
	 */
	private function matchIntSet(array $actualIds, string $operator, mixed $value): bool
	{
		if ('equals' === $operator && is_int($value)) {
			return in_array($value, $actualIds, true);
		}
		if ('in' === $operator && is_array($value)) {
			foreach ($value as $candidate) {
				if (is_int($candidate) && in_array($candidate, $actualIds, true)) {
					return true;
				}
			}
		}

		return false;
	}

	private function matchIntScalar(int $actualId, string $operator, mixed $value): bool
	{
		if ('equals' === $operator && is_int($value)) {
			return $actualId === $value;
		}
		if ('in' === $operator && is_array($value)) {
			return in_array($actualId, $value, true);
		}

		return false;
	}

	private function matchEmail(string $email, string $operator, mixed $value): bool
	{
		if ('equals' === $operator && is_string($value)) {
			return $this->patternMatcher->matchesEmailExact($email, $value);
		}
		if ('in' === $operator && is_array($value)) {
			foreach ($value as $pattern) {
				if (is_string($pattern) && $this->patternMatcher->matchesEmailExact($email, $pattern)) {
					return true;
				}
			}

			return false;
		}
		if ('domain_equals' === $operator && is_string($value)) {
			return $this->patternMatcher->matchesEmailDomain($email, $value);
		}

		return false;
	}

	private function matchPhone(string $phone, string $operator, mixed $value): bool
	{
		if ('equals' === $operator && is_string($value)) {
			return $this->patternMatcher->matchesPhoneExact($phone, $value);
		}
		if ('in' === $operator && is_array($value)) {
			foreach ($value as $pattern) {
				if (is_string($pattern) && $this->patternMatcher->matchesPhoneExact($phone, $pattern)) {
					return true;
				}
			}

			return false;
		}
		if ('prefix' === $operator && is_string($value)) {
			return $this->patternMatcher->matchesPhonePrefix($phone, $value);
		}
		if ('suffix' === $operator && is_string($value)) {
			return $this->patternMatcher->matchesPhoneSuffix($phone, $value);
		}

		return false;
	}
}
