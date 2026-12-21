<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Context-aware variant of OrderPlacementHookInterface.
 * inOrderTransaction() returns an immutable metadata bag passed directly to
 * postCommitOrderPlaced() after the enclosing DB transaction commits, avoiding
 * mutable per-request state leakage across rolled-back transactions.
 */
#[AutoconfigureTag('iikiti.ecommerce.context_aware_order_placement_hook')]
interface ContextAwareOrderPlacementHookInterface
{
	public function getPriority(): int;

	/**
	 * @return array<string, mixed>
	 */
	public function inOrderTransaction(OrderPlacementContext $context): array;

	/**
	 * @param array<string, mixed> $transactionResult
	 */
	public function postCommitOrderPlaced(OrderPlacementContext $context, array $transactionResult): void;
}
