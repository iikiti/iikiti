<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Message\SendOrderEmailMessage;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountEvaluatorInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderContext;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\ContextAwareCartDiscountEvaluatorInterface;
use iikiti\Extension\EcommerceCore\Contract\ContextAwareOrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Contract\ContextAwarePriceResolverInterface;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContext;
use iikiti\Extension\EcommerceCore\Contract\LineItemPricingContext;
use iikiti\Extension\EcommerceCore\Contract\OrderFulfillmentProcessorInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementContext;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableLineItem;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Shared transactional order-creation pipeline reused by direct checkout,
 * B2B approval conversion, and RFQ conversion.
 *
 * Enforces the Global Lock Ordering Invariant to prevent PostgreSQL deadlocks (40P01):
 *   1. Source record lock (Cart / B2bPurchaseApproval / B2bRfq) — acquired by caller
 *   2. External shipping/tax HTTP calls — completed BEFORE sequence/company/inventory locks
 *   3. StoreSettings lock (order_number sequence)
 *   4. B2bCompany / B2bCompanyMember / ecommerce_b2b_sequences (via hooks in priority order)
 *   5. Variants & inventory items sorted strictly ascending by ID
 *   6. Coupon advisory locks (sorted deterministically inside CouponRedemptionService)
 */
final class OrderCreationService
{
	/** @var list<PriceResolverInterface> */
	private array $priceResolvers = [];

	/** @var list<ContextAwarePriceResolverInterface> */
	private array $contextualPriceResolvers = [];

	/** @var list<CheckoutTenderInterface> */
	private array $checkoutTenders = [];

	/** @var list<CartDiscountEvaluatorInterface> */
	private array $cartDiscountEvaluators = [];

	/** @var list<ContextAwareCartDiscountEvaluatorInterface> */
	private array $contextualDiscountEvaluators = [];

	/** @var list<OrderPlacementHookInterface> */
	private array $orderPlacementHooks = [];

	/** @var list<ContextAwareOrderPlacementHookInterface> */
	private array $contextualOrderPlacementHooks = [];

	/**
	 * @param iterable<PriceResolverInterface>                     $priceResolvers
	 * @param iterable<ContextAwarePriceResolverInterface>         $contextualPriceResolvers
	 * @param iterable<CheckoutTenderInterface>                    $checkoutTenders
	 * @param iterable<CartDiscountEvaluatorInterface>             $cartDiscountEvaluators
	 * @param iterable<ContextAwareCartDiscountEvaluatorInterface> $contextualDiscountEvaluators
	 * @param iterable<OrderPlacementHookInterface>                $orderPlacementHooks
	 * @param iterable<ContextAwareOrderPlacementHookInterface>    $contextualOrderPlacementHooks
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly GuestOrderAccessGuard $guestGuard,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
		#[AutowireIterator('iikiti.ecommerce.price_resolver')]
		iterable $priceResolvers = [],
		#[AutowireIterator('iikiti.ecommerce.context_aware_price_resolver')]
		iterable $contextualPriceResolvers = [],
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
		private readonly ?CheckoutOrchestrator $checkoutOrchestrator = null,
		#[AutowireIterator('iikiti.ecommerce.checkout_tender')]
		iterable $checkoutTenders = [],
		#[Target('ecommerce_order')]
		private readonly ?WorkflowInterface $orderStateMachine = null,
		#[AutowireIterator('iikiti.ecommerce.cart_discount_evaluator')]
		iterable $cartDiscountEvaluators = [],
		#[AutowireIterator('iikiti.ecommerce.context_aware_cart_discount_evaluator')]
		iterable $contextualDiscountEvaluators = [],
		#[AutowireIterator('iikiti.ecommerce.order_placement_hook')]
		iterable $orderPlacementHooks = [],
		#[AutowireIterator('iikiti.ecommerce.context_aware_order_placement_hook')]
		iterable $contextualOrderPlacementHooks = [],
	) {
		foreach ($priceResolvers as $resolver) {
			$this->priceResolvers[] = $resolver;
		}
		usort($this->priceResolvers, static fn (PriceResolverInterface $a, PriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($contextualPriceResolvers as $ctxResolver) {
			$this->contextualPriceResolvers[] = $ctxResolver;
		}
		usort($this->contextualPriceResolvers, static fn (ContextAwarePriceResolverInterface $a, ContextAwarePriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($checkoutTenders as $tender) {
			$this->checkoutTenders[] = $tender;
		}
		usort($this->checkoutTenders, static fn (CheckoutTenderInterface $a, CheckoutTenderInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($cartDiscountEvaluators as $evaluator) {
			$this->cartDiscountEvaluators[] = $evaluator;
		}
		usort($this->cartDiscountEvaluators, static fn (CartDiscountEvaluatorInterface $a, CartDiscountEvaluatorInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($contextualDiscountEvaluators as $ctxEvaluator) {
			$this->contextualDiscountEvaluators[] = $ctxEvaluator;
		}
		usort($this->contextualDiscountEvaluators, static fn (ContextAwareCartDiscountEvaluatorInterface $a, ContextAwareCartDiscountEvaluatorInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($orderPlacementHooks as $hook) {
			$this->orderPlacementHooks[] = $hook;
		}
		usort($this->orderPlacementHooks, static fn (OrderPlacementHookInterface $a, OrderPlacementHookInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($contextualOrderPlacementHooks as $ctxHook) {
			$this->contextualOrderPlacementHooks[] = $ctxHook;
		}
		usort($this->contextualOrderPlacementHooks, static fn (ContextAwareOrderPlacementHookInterface $a, ContextAwareOrderPlacementHookInterface $b): int => $b->getPriority() <=> $a->getPriority());
	}

	/**
	 * Batch-loads variant rows and product taxonomy term IDs for a list of variant IDs.
	 *
	 * @param list<int> $variantIds
	 *
	 * @return array{variantsById: array<int, array<string, mixed>>, termsByProductId: array<int, list<int>>}
	 */
	public function batchLoadVariantsAndTerms(int $siteId, array $variantIds): array
	{
		$uniqueVariantIds = array_values(array_unique(array_filter($variantIds, static fn (int $id): bool => $id > 0)));
		sort($uniqueVariantIds);
		if ([] === $uniqueVariantIds) {
			return ['variantsById' => [], 'termsByProductId' => []];
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$variantRows = $conn->fetchAllAssociative(
			sprintf('SELECT id, product_id, sku, title, price_minor, tax_class_code, weight_grams FROM %s.ecommerce_product_variants WHERE id IN (:ids) AND site_id = :siteId AND enabled = TRUE ORDER BY id ASC', $qSchema),
			['ids' => $uniqueVariantIds, 'siteId' => $siteId],
			['ids' => ArrayParameterType::INTEGER],
		);
		$variantsById = [];
		$productIds = [];
		foreach ($variantRows as $vRow) {
			$vid = (int) $vRow['id'];
			$variantsById[$vid] = $vRow;
			$pid = (int) ($vRow['product_id'] ?? 0);
			if ($pid > 0) {
				$productIds[$pid] = $pid;
			}
		}

		$termsByProductId = [];
		if ([] !== $productIds) {
			$termRows = $conn->fetchAllAssociative(
				sprintf('SELECT object_id, term_id FROM %s.object_taxonomy_terms WHERE object_id IN (:pids) ORDER BY object_id ASC, term_id ASC', $qSchema),
				['pids' => array_values($productIds)],
				['pids' => ArrayParameterType::INTEGER],
			);
			foreach ($termRows as $tRow) {
				$termsByProductId[(int) $tRow['object_id']][] = (int) $tRow['term_id'];
			}
		}

		return ['variantsById' => $variantsById, 'termsByProductId' => $termsByProductId];
	}

	/**
	 * Resolves unit price for a line item using context-aware resolvers first,
	 * then falling back to legacy PriceResolverInterface implementations.
	 *
	 * @param list<int> $taxonomyTermIds
	 *
	 * @return array{unitPriceMinor: int, discountApplied: bool}
	 */
	public function resolveUnitPrice(
		int $siteId,
		int $variantId,
		int $quantity,
		string $currencyCode,
		int $baseUnitPriceMinor,
		CustomerPricingContext $pricingContext,
		?int $productId = null,
		array $taxonomyTermIds = [],
		?int $lineSubtotalMinor = null,
	): array {
		$baseMoney = Money::ofMinor(max(0, $baseUnitPriceMinor), $currencyCode);
		$lineCtx = new LineItemPricingContext(
			siteId: $siteId,
			variantId: $variantId,
			quantity: $quantity,
			currencyCode: $currencyCode,
			baseUnitPrice: $baseMoney,
			customerContext: $pricingContext,
			productId: $productId,
			taxonomyTermIds: $taxonomyTermIds,
			lineSubtotalMinor: $lineSubtotalMinor ?? (max(0, $baseUnitPriceMinor) * $quantity),
		);

		foreach ($this->contextualPriceResolvers as $ctxResolver) {
			$resolved = $ctxResolver->resolveContextualUnitPrice($lineCtx);
			if (null !== $resolved) {
				return [
					'unitPriceMinor' => max(0, $resolved->amountMinor),
					'discountApplied' => $resolved->amountMinor < $baseUnitPriceMinor,
				];
			}
		}

		foreach ($this->priceResolvers as $resolver) {
			$resolved = $resolver->resolveUnitPrice($siteId, $variantId, $quantity, $currencyCode, $pricingContext->userGroupIds);
			if (null !== $resolved) {
				return [
					'unitPriceMinor' => max(0, $resolved->amountMinor),
					'discountApplied' => $resolved->amountMinor < $baseUnitPriceMinor,
				];
			}
		}

		return ['unitPriceMinor' => max(0, $baseUnitPriceMinor), 'discountApplied' => false];
	}

	/**
	 * Creates an Order inside the caller's active DB transaction after source locks
	 * and external shipping/tax quotes have been resolved.
	 *
	 * @param list<array{variantId: int, productId: int, sku: string, title: string, quantity: int, unitPriceMinor: int, totalMinor: int, taxClassCode: string, taxonomyTermIds: list<int>}> $lines
	 * @param list<array<string, mixed>>                                                                                                                                                     $requestedTenders
	 * @param array<string, mixed>                                                                                                                                                           $fulfillmentSelection
	 * @param array<string, mixed>                                                                                                                                                           $destination
	 * @param array<string, mixed>                                                                                                                                                           $metadata
	 *
	 * @return array{
	 *     order: Order,
	 *     rawGuestToken: string|null,
	 *     remainingDueMinor: int,
	 *     appliedTenders: list<array<string, mixed>>,
	 *     placementContext: OrderPlacementContext,
	 *     contextualHookResults: list<array{hook: ContextAwareOrderPlacementHookInterface, result: array<string, mixed>}>,
	 *     mergedMeta: array<string, mixed>
	 * }
	 */
	public function createOrderInTransaction(
		int $siteId,
		?int $cartId,
		?int $userId,
		bool $isAuthenticated,
		string $customerEmail,
		?string $customerPhone,
		CustomerPricingContext $pricingContext,
		array $lines,
		string $currency,
		Money $fulfillmentFee,
		string $fulfillmentFeeLabel,
		string $fulfillmentMode,
		array $fulfillmentSelection,
		?OrderFulfillmentProcessorInterface $fulfillmentProcessor,
		array $destination,
		?string $effectiveVatId,
		?string $appliedCouponCode,
		bool $priceListOrAccountDiscountApplied,
		array $requestedTenders = [],
		string $salesChannel = 'online',
		string $paymentMethod = 'standard',
		array $metadata = [],
		bool $skipDiscountEvaluators = false,
		?Money $explicitDiscountOverride = null,
		?string $explicitDiscountLabel = null,
		?Money $explicitTaxOverride = null,
	): array {
		// Fail closed immediately on net_terms without an active B2B company.
		if ('net_terms' === $paymentMethod && null === $pricingContext->companyId) {
			throw new \DomainException('Net payment terms require an active B2B company account.');
		}
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$settings = $this->settingsRepository->getOrCreateForSite($siteId);

		$subtotalMinor = 0;
		$totalQty = 0;
		$productIds = [];
		$taxonomyTermIds = [];
		$priceableItems = [];
		$orderLineSnapshots = [];

		// Sort lines by variantId ascending to preserve canonical lock ordering.
		usort($lines, static fn (array $a, array $b): int => $a['variantId'] <=> $b['variantId']);

		foreach ($lines as $line) {
			$subtotalMinor += $line['totalMinor'];
			$totalQty += $line['quantity'];
			if ($line['productId'] > 0) {
				$productIds[$line['productId']] = $line['productId'];
			}
			foreach ($line['taxonomyTermIds'] as $tid) {
				$taxonomyTermIds[$tid] = $tid;
			}
			$orderLineSnapshots[] = [
				'orderItemId' => 0,
				'productId' => $line['productId'],
				'variantId' => $line['variantId'],
				'sku' => $line['sku'],
				'title' => $line['title'],
				'quantity' => $line['quantity'],
				'unitPriceMinor' => $line['unitPriceMinor'],
				'totalMinor' => $line['totalMinor'],
			];
			$priceableItems[] = new PriceableLineItem(
				productId: $line['productId'],
				variantId: $line['variantId'],
				sku: $line['sku'],
				quantity: $line['quantity'],
				unitPrice: Money::ofMinor($line['unitPriceMinor'], $currency),
				lineTotal: Money::ofMinor($line['totalMinor'], $currency),
				taxClassCode: $line['taxClassCode'],
				taxonTermIds: $line['taxonomyTermIds'],
			);
		}

		$subtotalMoney = Money::ofMinor($subtotalMinor, $currency);
		$snapshot = new PriceableCartSnapshot(
			siteId: $siteId,
			currencyCode: $currency,
			userId: $userId,
			customerGroupIds: $pricingContext->userGroupIds,
			items: $priceableItems,
			subtotal: $subtotalMoney,
			shippingTotal: $fulfillmentFee,
			appliedCouponCode: $appliedCouponCode,
		);

		$isFirstOrder = null;
		if (null !== $userId && $userId > 0) {
			$priorCount = (int) $conn->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s.ecommerce_orders WHERE site_id = :siteId AND user_id = :userId', $qSchema),
				['siteId' => $siteId, 'userId' => $userId],
			);
			$isFirstOrder = 0 === $priorCount;
		}

		$preOrderCtx = new OrderPlacementContext(
			siteId: $siteId,
			orderId: 0,
			orderNumber: '',
			cartId: $cartId,
			userId: $userId,
			isAuthenticated: $isAuthenticated,
			customerEmail: $customerEmail,
			customerPhone: $customerPhone,
			pricingContext: $pricingContext,
			appliedCouponCode: $appliedCouponCode,
			currencyCode: $currency,
			subtotalMinor: $subtotalMinor,
			totalItemQuantity: $totalQty,
			productIds: array_values($productIds),
			taxonomyTermIds: array_values($taxonomyTermIds),
			isFirstOrder: $isFirstOrder,
			priceListOrAccountDiscountApplied: $priceListOrAccountDiscountApplied,
			orderLineSnapshots: $orderLineSnapshots,
			metadata: $metadata,
		);

		$discountLines = [];
		$totalDiscountMinor = 0;
		if (null !== $explicitDiscountOverride && $explicitDiscountOverride->amountMinor > 0) {
			$appliedMinor = min($explicitDiscountOverride->amountMinor, $subtotalMinor);
			$totalDiscountMinor = $appliedMinor;
			$discountLines[] = [
				'type' => 'quote_discount',
				'label' => $explicitDiscountLabel ?? 'Quote Discount',
				'amountMinor' => $appliedMinor,
			];
		} elseif (!$skipDiscountEvaluators) {
			foreach ($this->contextualDiscountEvaluators as $ctxEvaluator) {
				foreach ($ctxEvaluator->evaluateContextualDiscounts($snapshot, $preOrderCtx) as $dLine) {
					if ($dLine->amountMinor <= 0) {
						continue;
					}
					$remainingCap = max(0, $subtotalMinor - $totalDiscountMinor);
					if ($remainingCap <= 0) {
						break 2;
					}
					$appliedMinor = min($dLine->amountMinor, $remainingCap);
					$totalDiscountMinor += $appliedMinor;
					$discountLines[] = [
						'type' => $dLine->type,
						'label' => $dLine->label,
						'amountMinor' => $appliedMinor,
					];
				}
			}
			foreach ($this->cartDiscountEvaluators as $evaluator) {
				foreach ($evaluator->evaluateCartDiscounts($siteId, $cartId ?? 0, $snapshot) as $dLine) {
					if ($dLine->amountMinor <= 0) {
						continue;
					}
					$remainingCap = max(0, $subtotalMinor - $totalDiscountMinor);
					if ($remainingCap <= 0) {
						break 2;
					}
					$appliedMinor = min($dLine->amountMinor, $remainingCap);
					$totalDiscountMinor += $appliedMinor;
					$discountLines[] = [
						'type' => $dLine->type,
						'label' => $dLine->label,
						'amountMinor' => $appliedMinor,
					];
				}
			}
		}

		$discountMoney = Money::ofMinor($totalDiscountMinor, $currency);
		$taxMoney = Money::zero($currency);
		$vatReverseCharge = false;
		$taxCalculationRef = null;
		$taxProviderCode = null;
		$taxDestination = $destination;
		$taxDestination['vatId'] = $effectiveVatId;

		if (null !== $explicitTaxOverride) {
			$taxMoney = $explicitTaxOverride;
			$grandTotalMoney = Money::ofMinor(max(0, $subtotalMinor - $totalDiscountMinor + $fulfillmentFee->amountMinor + $taxMoney->amountMinor), $currency);
		} elseif (null !== $this->checkoutOrchestrator && '' !== ($taxDestination['country'] ?? '')) {
			$totals = $this->checkoutOrchestrator->computeTotals(
				cart: $snapshot,
				destination: $taxDestination,
				shippingAmount: $fulfillmentFee,
				discountAmount: $discountMoney,
				taxInclusive: $settings->isTaxInclusive(),
			);
			$taxMoney = $totals['tax'];
			$grandTotalMoney = $totals['grandTotal'];
			$vatReverseCharge = $totals['reverseCharge'];
			$taxCalculationRef = $totals['calculationRef'];
			$taxProviderCode = $totals['providerCode'];
		} else {
			$grandTotalMoney = Money::ofMinor(max(0, $subtotalMinor - $totalDiscountMinor + $fulfillmentFee->amountMinor), $currency);
		}

		// Step 3 of Global Lock Ordering Invariant: lock StoreSettings AFTER external HTTP calls.
		if (null !== $settings->getId()) {
			$this->entityManager->lock($settings, LockMode::PESSIMISTIC_WRITE);
			$this->entityManager->refresh($settings);
		}

		$seq = $settings->getNextOrderSequence();
		$settings->setNextOrderSequence($seq + 1);
		$orderNumber = $settings->getOrderNumberPrefix().$seq;

		$createdOrder = new Order($siteId, $orderNumber, $customerEmail, $grandTotalMoney, $userId);
		$createdOrder->setFulfillmentMode($fulfillmentMode);
		$createdOrder->setSalesChannel($salesChannel);
		$createdOrder->setCustomerVatId($effectiveVatId);
		$createdOrder->setVatReverseCharge($vatReverseCharge);
		$createdOrder->setTaxCalculationRef($taxCalculationRef);
		$createdOrder->setTaxProviderCode($taxProviderCode);
		if ('shipping' === $fulfillmentMode) {
			$createdOrder->setShippingMethodCode(is_string($fulfillmentSelection['shippingMethodCode'] ?? null) ? $fulfillmentSelection['shippingMethodCode'] : null);
			if (is_array($fulfillmentSelection['shippingAddress'] ?? null) && [] !== $fulfillmentSelection['shippingAddress']) {
				$createdOrder->setShippingAddressJson($fulfillmentSelection['shippingAddress']);
			}
		} else {
			$createdOrder->setPickupLocationId(is_int($fulfillmentSelection['pickupLocationId'] ?? null) ? $fulfillmentSelection['pickupLocationId'] : null);
			$createdOrder->setPickupWindow(
				$fulfillmentSelection['pickupWindowStart'] instanceof \DateTimeImmutable ? $fulfillmentSelection['pickupWindowStart'] : null,
				$fulfillmentSelection['pickupWindowEnd'] instanceof \DateTimeImmutable ? $fulfillmentSelection['pickupWindowEnd'] : null,
			);
		}

		$rawGuestToken = null;
		if (null === $userId) {
			$rawGuestToken = $this->guestGuard->mintToken();
			$createdOrder->setGuestAccessTokenHash(
				$this->guestGuard->hashToken($rawGuestToken),
				new \DateTimeImmutable()->modify('+7 days'),
			);
		}

		$this->entityManager->persist($createdOrder);
		$this->entityManager->flush();

		$orderId = (int) $createdOrder->getId();
		foreach ($orderLineSnapshots as $idx => $snap) {
			$insertedItemId = (int) $conn->fetchOne(
				sprintf('INSERT INTO %s.ecommerce_order_items (order_id, variant_id, sku, title, quantity, unit_price_minor, total_minor) VALUES (:orderId, :variantId, :sku, :title, :quantity, :unitPriceMinor, :totalMinor) RETURNING id', $qSchema),
				[
					'orderId' => $orderId,
					'variantId' => $snap['variantId'],
					'sku' => $snap['sku'],
					'title' => $snap['title'],
					'quantity' => $snap['quantity'],
					'unitPriceMinor' => $snap['unitPriceMinor'],
					'totalMinor' => $snap['totalMinor'],
				],
			);
			$orderLineSnapshots[$idx]['orderItemId'] = $insertedItemId;
		}

		foreach ($discountLines as $dLine) {
			$conn->executeStatement(
				sprintf('INSERT INTO %s.ecommerce_order_adjustments (order_id, type, label, amount_minor) VALUES (:orderId, :type, :label, :amountMinor)', $qSchema),
				[
					'orderId' => $orderId,
					'type' => $dLine['type'],
					'label' => $dLine['label'],
					'amountMinor' => -abs($dLine['amountMinor']),
				],
			);
		}

		if ($taxMoney->amountMinor > 0) {
			$conn->executeStatement(
				sprintf('INSERT INTO %s.ecommerce_order_adjustments (order_id, type, label, amount_minor) VALUES (:orderId, :type, :label, :amountMinor)', $qSchema),
				[
					'orderId' => $orderId,
					'type' => 'tax',
					'label' => 'Tax',
					'amountMinor' => $taxMoney->amountMinor,
				],
			);
		}

		if ($fulfillmentFee->amountMinor > 0) {
			$conn->executeStatement(
				sprintf('INSERT INTO %s.ecommerce_order_adjustments (order_id, type, label, amount_minor) VALUES (:orderId, :type, :label, :amountMinor)', $qSchema),
				[
					'orderId' => $orderId,
					'type' => 'shipping' === $fulfillmentMode ? 'shipping' : 'pickup_fee',
					'label' => $fulfillmentFeeLabel,
					'amountMinor' => $fulfillmentFee->amountMinor,
				],
			);
		}

		// Transition net_terms orders to awaiting_payment without calling confirm_payment.
		if ('net_terms' === $paymentMethod) {
			if (null !== $this->orderStateMachine && $this->orderStateMachine->can($createdOrder, 'submit_checkout')) {
				$this->orderStateMachine->apply($createdOrder, 'submit_checkout');
			} else {
				$createdOrder->setState(Order::STATE_AWAITING_PAYMENT);
			}
			$this->entityManager->flush();
		}

		$placementContext = new OrderPlacementContext(
			siteId: $siteId,
			orderId: $orderId,
			orderNumber: $orderNumber,
			cartId: $cartId,
			userId: $userId,
			isAuthenticated: $isAuthenticated,
			customerEmail: $customerEmail,
			customerPhone: $customerPhone,
			pricingContext: $pricingContext,
			appliedCouponCode: $appliedCouponCode,
			currencyCode: $currency,
			subtotalMinor: $subtotalMinor,
			totalItemQuantity: $totalQty,
			productIds: array_values($productIds),
			taxonomyTermIds: array_values($taxonomyTermIds),
			isFirstOrder: $isFirstOrder,
			priceListOrAccountDiscountApplied: $priceListOrAccountDiscountApplied,
			orderLineSnapshots: $orderLineSnapshots,
			metadata: array_merge($metadata, [
				'paymentMethod' => $paymentMethod,
				'discountMinor' => $totalDiscountMinor,
				'taxMinor' => $taxMoney->amountMinor,
				'shippingMinor' => $fulfillmentFee->amountMinor,
				'grandTotalMinor' => $grandTotalMoney->amountMinor,
			]),
		);

		// Canonical Global Lock Ordering Invariant:
		//   Steps 4-6: Pre-inventory contextual hooks (priority >= 150, e.g. B2bOrderPlacementHook)
		//   Step 7:    Legacy order placement hooks (inventory reservations sorted by variant ID)
		//   Step 8:    Post-inventory contextual hooks (priority < 150, e.g. CouponOrderPlacementHook)
		$contextualHookResults = [];
		$mergedMeta = [];
		foreach ($this->contextualOrderPlacementHooks as $ctxHook) {
			if ($ctxHook->getPriority() < 150) {
				continue;
			}
			$result = $ctxHook->inOrderTransaction($placementContext);
			$contextualHookResults[] = ['hook' => $ctxHook, 'result' => $result];
			if ([] !== $result) {
				$mergedMeta = array_merge($mergedMeta, $result);
			}
		}

		// Fail closed if net_terms completed pre-inventory hooks without issuing an invoice.
		if ('net_terms' === $paymentMethod && ($mergedMeta['invoiceIssued'] ?? false) !== true) {
			throw new \DomainException('Net payment terms require a valid B2B invoice.');
		}

		foreach ($this->orderPlacementHooks as $hook) {
			$hook->inOrderTransaction($siteId, $orderId, $cartId ?? 0, $orderLineSnapshots);
		}

		foreach ($this->contextualOrderPlacementHooks as $ctxHook) {
			if ($ctxHook->getPriority() >= 150) {
				continue;
			}
			$result = $ctxHook->inOrderTransaction($placementContext);
			$contextualHookResults[] = ['hook' => $ctxHook, 'result' => $result];
			if ([] !== $result) {
				$mergedMeta = array_merge($mergedMeta, $result);
			}
		}

		if (null !== $fulfillmentProcessor) {
			$fulfillmentProcessor->processInTransaction(
				siteId: $siteId,
				orderId: $orderId,
				orderNumber: $orderNumber,
				cart: $snapshot,
				selection: $fulfillmentSelection,
				customerContext: ['email' => $customerEmail, 'userId' => $userId],
			);
		}

		$remainingDue = $grandTotalMoney;
		$appliedTenders = [];
		if ([] !== $requestedTenders && [] !== $this->checkoutTenders) {
			$tenderContext = new CheckoutTenderContext(
				siteId: $siteId,
				orderId: $orderId,
				orderNumber: $orderNumber,
				userId: $userId,
				customerEmail: $customerEmail,
				currencyCode: $currency,
				requestedTenders: $requestedTenders,
			);
			foreach ($this->checkoutTenders as $tender) {
				if ($remainingDue->amountMinor <= 0) {
					break;
				}
				$result = $tender->applyInTransaction($tenderContext, $remainingDue);
				if ($result->appliedAmount->amountMinor <= 0) {
					continue;
				}
				$appliedMinor = min($remainingDue->amountMinor, $result->appliedAmount->amountMinor);
				$remainingDue = Money::ofMinor($remainingDue->amountMinor - $appliedMinor, $currency);
				$appliedTenders[] = [
					'type' => $tender->getCode(),
					'amountMinor' => $appliedMinor,
					'metadata' => $result->metadata,
				];
				foreach ($result->adjustments as $adj) {
					$conn->executeStatement(
						sprintf('INSERT INTO %s.ecommerce_order_adjustments (order_id, type, label, amount_minor) VALUES (:orderId, :type, :label, :amountMinor)', $qSchema),
						[
							'orderId' => $orderId,
							'type' => $adj['type'],
							'label' => $adj['label'],
							'amountMinor' => -abs($adj['amountMinor']),
						],
					);
				}
			}
			if ([] !== $appliedTenders && 'net_terms' !== $paymentMethod) {
				if (null !== $this->orderStateMachine) {
					if ($this->orderStateMachine->can($createdOrder, 'submit_checkout')) {
						$this->orderStateMachine->apply($createdOrder, 'submit_checkout');
					}
					if (0 === $remainingDue->amountMinor && $this->orderStateMachine->can($createdOrder, 'confirm_payment')) {
						$this->orderStateMachine->apply($createdOrder, 'confirm_payment');
						$createdOrder->setPaidAt(new \DateTimeImmutable());
					}
				} else {
					$createdOrder->setState(0 === $remainingDue->amountMinor ? Order::STATE_PAID : Order::STATE_AWAITING_PAYMENT);
					if (0 === $remainingDue->amountMinor) {
						$createdOrder->setPaidAt(new \DateTimeImmutable());
					}
				}
			}
		}

		$this->entityManager->flush();

		return [
			'order' => $createdOrder,
			'rawGuestToken' => $rawGuestToken,
			'remainingDueMinor' => $remainingDue->amountMinor,
			'appliedTenders' => $appliedTenders,
			'placementContext' => $placementContext,
			'contextualHookResults' => $contextualHookResults,
			'mergedMeta' => $mergedMeta,
		];
	}

	/**
	 * Runs post-commit notifications, hooks, audit, and OrderPlacedEvent dispatch.
	 *
	 * @param array{
	 *     order: Order,
	 *     placementContext: OrderPlacementContext,
	 *     contextualHookResults: list<array{hook: ContextAwareOrderPlacementHookInterface, result: array<string, mixed>}>
	 * } $creationResult
	 */
	public function dispatchPostCommit(array $creationResult, ?OrderFulfillmentProcessorInterface $fulfillmentProcessor = null): void
	{
		$order = $creationResult['order'];
		$ctx = $creationResult['placementContext'];
		$orderId = (int) $order->getId();

		if (null !== $fulfillmentProcessor) {
			$fulfillmentProcessor->postCommit($ctx->siteId, $orderId);
		}
		foreach ($this->orderPlacementHooks as $hook) {
			$hook->postCommitOrderPlaced($ctx->siteId, $orderId, $ctx->cartId ?? 0);
		}
		foreach ($creationResult['contextualHookResults'] as $entry) {
			$entry['hook']->postCommitOrderPlaced($ctx, $entry['result']);
		}

		$this->auditRecorder->record(
			summary: sprintf('Placed order %s', $order->getOrderNumber()),
			action: 'ecom_order_placed',
			objectType: 'ecommerce_orders',
			objectId: $order->getId(),
			siteId: $ctx->siteId,
		);
		$this->messageBus->dispatch(new SendOrderEmailMessage(
			siteId: $ctx->siteId,
			orderId: $orderId,
			templateKey: 'order_confirmation',
		));
		$this->eventDispatcher?->dispatch(new OrderPlacedEvent(
			siteId: $ctx->siteId,
			orderId: $orderId,
			orderNumber: $order->getOrderNumber(),
			totalMinor: $order->getTotal()->amountMinor,
			currencyCode: $order->getTotal()->currencyCode,
			userId: $ctx->userId,
			cartId: $ctx->cartId ?? 0,
			orderState: $order->getState(),
		));
	}
}
