<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePromotions\Contract\PromotionActionApplicatorInterface;
use iikiti\Extension\EcommercePromotions\Contract\PromotionRuleCheckerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Evaluates promotion rules and applies discount actions in priority order,
 * respecting exclusive vs. stackable flags and clamping total discount to cart subtotal.
 */
final readonly class PricingEngine
{
	/** @var array<string, PromotionRuleCheckerInterface> */
	private array $ruleCheckers;

	/** @var array<string, PromotionActionApplicatorInterface> */
	private array $actionApplicators;

	/**
	 * @param iterable<PromotionRuleCheckerInterface>      $ruleCheckers
	 * @param iterable<PromotionActionApplicatorInterface> $actionApplicators
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.promotion_rule')]
		iterable $ruleCheckers = [],
		#[AutowireIterator('iikiti.ecommerce.promotion_action')]
		iterable $actionApplicators = [],
		private ?ReleasePromotionOverlayService $releaseOverlay = null,
	) {
		$rules = [];
		foreach ($ruleCheckers as $checker) {
			$rules[$checker->getType()] = $checker;
		}
		$this->ruleCheckers = $rules;

		$actions = [];
		foreach ($actionApplicators as $applicator) {
			$actions[$applicator->getType()] = $applicator;
		}
		$this->actionApplicators = $actions;
	}

	/**
	 * @param list<array{
	 *     name: string,
	 *     priority?: int,
	 *     exclusive?: bool,
	 *     rules: list<array{type: string, config: array<string, mixed>}>,
	 *     actions: list<array{type: string, config: array<string, mixed>}>
	 * }> $promotions
	 *
	 * @return array{totalDiscount: Money, applied: list<array{name: string, discount: Money}>}
	 */
	public function evaluatePromotions(PriceableCartInterface $cart, array $promotions): array
	{
		if (null !== $this->releaseOverlay) {
			$promotions = $this->releaseOverlay->applyOverlay($promotions);
		}
		usort($promotions, static fn (array $a, array $b): int => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));

		$currency = $cart->getCurrencyCode();
		$subtotal = $cart->getSubtotal();
		$totalDiscount = Money::zero($currency);
		$applied = [];

		foreach ($promotions as $promo) {
			if (!$this->isEligible($cart, $promo['rules'])) {
				continue;
			}

			$promoDiscount = Money::zero($currency);
			foreach ($promo['actions'] as $actionSpec) {
				$applicator = $this->actionApplicators[$actionSpec['type']] ?? null;
				if (null === $applicator) {
					continue;
				}
				$promoDiscount = $promoDiscount->add($applicator->calculateDiscount($cart, $actionSpec['config']));
			}

			if ($promoDiscount->isPositive()) {
				$remaining = $subtotal->subtract($totalDiscount);
				if ($promoDiscount->compareTo($remaining) > 0) {
					$promoDiscount = $remaining;
				}
				if ($promoDiscount->isPositive()) {
					$totalDiscount = $totalDiscount->add($promoDiscount);
					$applied[] = ['name' => $promo['name'], 'discount' => $promoDiscount];
				}
				if (($promo['exclusive'] ?? false) === true) {
					break;
				}
			}
		}

		return [
			'totalDiscount' => $totalDiscount,
			'applied' => $applied,
		];
	}

	/**
	 * @param list<array{type: string, config: array<string, mixed>}> $rules
	 */
	private function isEligible(PriceableCartInterface $cart, array $rules): bool
	{
		foreach ($rules as $ruleSpec) {
			$checker = $this->ruleCheckers[$ruleSpec['type']] ?? null;
			if (null === $checker || !$checker->isEligible($cart, $ruleSpec['config'])) {
				return false;
			}
		}

		return true;
	}
}
