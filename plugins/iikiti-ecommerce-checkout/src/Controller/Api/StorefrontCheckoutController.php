<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Entity\CartItem;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Message\SendOrderEmailMessage;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCheckout\Service\CheckoutOrchestrator;
use iikiti\Extension\EcommerceCheckout\Service\GuestOrderAccessGuard;
use iikiti\Extension\EcommerceCheckout\Service\PriceableCartSnapshot;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountEvaluatorInterface;
use iikiti\Extension\EcommerceCore\Contract\CartLinePriceResolverInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderContext;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\FulfillmentOptionProviderInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderFulfillmentProcessorInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableLineItem;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Exception\ShippingRateUnavailableException;
use iikiti\Extension\EcommerceCore\Exception\TaxCalculationUnavailableException;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/checkout')]
final class StorefrontCheckoutController extends AbstractController
{
	private const CART_COOKIE_NAME = 'iikiti_cart';

	/** @var list<PriceResolverInterface> */
	private array $priceResolvers = [];

	/** @var list<CheckoutTenderInterface> */
	private array $checkoutTenders = [];

	/** @var list<FulfillmentOptionProviderInterface> */
	private array $fulfillmentProviders = [];

	/** @var list<OrderFulfillmentProcessorInterface> */
	private array $fulfillmentProcessors = [];

	/** @var list<CartDiscountEvaluatorInterface> */
	private array $cartDiscountEvaluators = [];

	/** @var list<OrderPlacementHookInterface> */
	private array $orderPlacementHooks = [];

	/** @var list<CartLinePriceResolverInterface> */
	private array $cartLinePriceResolvers = [];

	/**
	 * @param iterable<PriceResolverInterface>             $priceResolvers
	 * @param iterable<CheckoutTenderInterface>            $checkoutTenders
	 * @param iterable<FulfillmentOptionProviderInterface> $fulfillmentProviders
	 * @param iterable<OrderFulfillmentProcessorInterface> $fulfillmentProcessors
	 * @param iterable<CartDiscountEvaluatorInterface>     $cartDiscountEvaluators
	 * @param iterable<OrderPlacementHookInterface>        $orderPlacementHooks
	 * @param iterable<CartLinePriceResolverInterface>     $cartLinePriceResolvers
	 */
	public function __construct(
		private readonly CartService $cartService,
		private readonly EntityManagerInterface $entityManager,
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly GuestOrderAccessGuard $guestGuard,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
		#[Autowire(service: 'limiter.ecommerce_checkout_submit')]
		private readonly RateLimiterFactory $checkoutSubmitLimiter,
		#[AutowireIterator('iikiti.ecommerce.price_resolver')]
		iterable $priceResolvers = [],
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
		private readonly ?CheckoutOrchestrator $checkoutOrchestrator = null,
		#[AutowireIterator('iikiti.ecommerce.checkout_tender')]
		iterable $checkoutTenders = [],
		#[Target('ecommerce_order')]
		private readonly ?WorkflowInterface $orderStateMachine = null,
		private readonly ?StoreHoursEvaluator $hoursEvaluator = null,
		#[AutowireIterator('iikiti.ecommerce.fulfillment_provider')]
		iterable $fulfillmentProviders = [],
		#[AutowireIterator('iikiti.ecommerce.fulfillment_processor')]
		iterable $fulfillmentProcessors = [],
		#[Autowire(service: 'limiter.ecommerce_bopis_availability')]
		private readonly ?RateLimiterFactory $availabilityLimiter = null,
		#[AutowireIterator('iikiti.ecommerce.cart_discount_evaluator')]
		iterable $cartDiscountEvaluators = [],
		#[AutowireIterator('iikiti.ecommerce.order_placement_hook')]
		iterable $orderPlacementHooks = [],
		#[AutowireIterator('iikiti.ecommerce.cart_line_price_resolver')]
		iterable $cartLinePriceResolvers = [],
	) {
		foreach ($priceResolvers as $resolver) {
			$this->priceResolvers[] = $resolver;
		}
		usort($this->priceResolvers, static fn (PriceResolverInterface $a, PriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($checkoutTenders as $tender) {
			$this->checkoutTenders[] = $tender;
		}
		usort($this->checkoutTenders, static fn (CheckoutTenderInterface $a, CheckoutTenderInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($fulfillmentProviders as $provider) {
			$this->fulfillmentProviders[] = $provider;
		}
		foreach ($fulfillmentProcessors as $processor) {
			$this->fulfillmentProcessors[] = $processor;
		}
		foreach ($cartDiscountEvaluators as $evaluator) {
			$this->cartDiscountEvaluators[] = $evaluator;
		}
		usort($this->cartDiscountEvaluators, static fn (CartDiscountEvaluatorInterface $a, CartDiscountEvaluatorInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($orderPlacementHooks as $hook) {
			$this->orderPlacementHooks[] = $hook;
		}
		usort($this->orderPlacementHooks, static fn (OrderPlacementHookInterface $a, OrderPlacementHookInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($cartLinePriceResolvers as $lineResolver) {
			$this->cartLinePriceResolvers[] = $lineResolver;
		}
		usort($this->cartLinePriceResolvers, static fn (CartLinePriceResolverInterface $a, CartLinePriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
	}

	#[Route('/fulfillment-options', name: 'api_ecommerce_v1_checkout_fulfillment_options', methods: ['POST'])]
	public function fulfillmentOptions(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (null !== $this->availabilityLimiter && !$this->availabilityLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}
		$cart = $this->resolveCart($siteId, $request);
		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);

		$hoursJson = $settings->getStoreHoursJson();
		$definition = null !== $hoursJson ?
			StoreScheduleDefinition::fromArray($hoursJson, $settings->getStoreTimezone()) :
			StoreScheduleDefinition::alwaysOpen($settings->getStoreTimezone());
		$storeHours = null !== $this->hoursEvaluator ? $this->hoursEvaluator->evaluate($definition)->toArray() : ['isOpen' => true];
		$storeHours['closedBehavior'] = $settings->getClosedBehavior();
		$storeHours['closedMessage'] = $settings->getClosedMessage();

		$data = json_decode($request->getContent(), true);
		$context = is_array($data) ? $data : [];

		$shippingOptions = ['available' => false, 'methods' => []];
		$pickupOptions = ['available' => false, 'locations' => []];

		if (null !== $cart) {
			$items = $this->cartService->getItems($cart);
			$priceable = [];
			$subtotal = 0;
			foreach ($items as $item) {
				$line = $item->getUnitPriceMinor() * $item->getQuantity();
				$subtotal += $line;
				$priceable[] = new PriceableLineItem(
					productId: 0,
					variantId: $item->getVariantId(),
					sku: 'SKU-'.$item->getVariantId(),
					quantity: $item->getQuantity(),
					unitPrice: Money::ofMinor($item->getUnitPriceMinor(), $settings->getBaseCurrency()),
					lineTotal: Money::ofMinor($line, $settings->getBaseCurrency()),
				);
			}
			$snapshot = new PriceableCartSnapshot(
				siteId: $siteId,
				currencyCode: $settings->getBaseCurrency(),
				userId: $cart->getUserId(),
				customerGroupIds: [],
				items: $priceable,
				subtotal: Money::ofMinor($subtotal, $settings->getBaseCurrency()),
				shippingTotal: Money::zero($settings->getBaseCurrency()),
				appliedCouponCode: $cart->getAppliedCouponCode(),
			);

			foreach ($this->fulfillmentProviders as $provider) {
				if ('shipping' === $provider->getMode()) {
					$shippingOptions = $provider->getOptions($siteId, $snapshot, $context);
				} elseif ('pickup' === $provider->getMode()) {
					$pickupOptions = $provider->getOptions($siteId, $snapshot, $context);
				}
			}
		}

		$response = $this->json([
			'storeHours' => $storeHours,
			'shipping' => $shippingOptions,
			'pickup' => $pickupOptions,
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/place-order', name: 'api_ecommerce_v1_checkout_place_order', methods: ['POST'])]
	public function placeOrder(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin checkout request rejected.'], 403);
		}
		if (!$this->checkoutSubmitLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$email = is_array($data) && is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $this->json(['error' => 'A valid customer email is required.'], 422);
		}

		$cart = $this->resolveCart($siteId, $request);
		if (null === $cart || null === $cart->getId()) {
			return $this->json(['error' => 'Active cart not found.'], 422);
		}
		$cartId = $cart->getId();

		// Enforce site Store Hours open/closed policy before starting order placement transaction.
		$preSettings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);
		$hoursJson = $preSettings->getStoreHoursJson();
		$closedBehavior = $preSettings->getClosedBehavior();
		$fulfillmentMode = $cart->getFulfillmentMode();
		if (null !== $this->hoursEvaluator && null !== $hoursJson) {
			$definition = StoreScheduleDefinition::fromArray($hoursJson, $preSettings->getStoreTimezone());
			$evaluation = $this->hoursEvaluator->evaluate($definition);
			if (!$evaluation->isOpen) {
				if (StoreSettings::CLOSED_BEHAVIOR_BLOCK_CHECKOUT === $closedBehavior) {
					return $this->json([
						'error' => 'store_closed',
						'message' => $preSettings->getClosedMessage() ?? 'The store is currently closed for new orders.',
						'nextOpenAt' => $evaluation->nextOpenAt?->format(\DateTimeInterface::ATOM),
					], 423);
				}
				if (StoreSettings::CLOSED_BEHAVIOR_ALLOW_SCHEDULED === $closedBehavior && 'pickup' === $fulfillmentMode) {
					$pickupStart = $cart->getPickupWindowStart();
					if (null === $pickupStart || (null !== $evaluation->nextOpenAt && $pickupStart < $evaluation->nextOpenAt)) {
						return $this->json([
							'error' => 'scheduled_window_required',
							'message' => 'Store is currently closed; select a pickup window at or after the next open time.',
							'nextOpenAt' => $evaluation->nextOpenAt?->format(\DateTimeInterface::ATOM),
						], 422);
					}
				}
			}
		}

		$fulfillmentSelection = [
			'fulfillmentMode' => $fulfillmentMode,
			'shippingMethodCode' => is_string($data['shippingMethodCode'] ?? null) ? trim($data['shippingMethodCode']) : $cart->getShippingMethodCode(),
			'shippingAddress' => is_array($data['shippingAddress'] ?? null) ? $data['shippingAddress'] : [],
			'pickupLocationId' => $cart->getPickupLocationId(),
			'pickupWindowStart' => $cart->getPickupWindowStart(),
			'pickupWindowEnd' => $cart->getPickupWindowEnd(),
			'pickupPersonName' => is_string($data['pickupPersonName'] ?? null) ? trim($data['pickupPersonName']) : null,
		];

		$fulfillmentProcessor = null;
		foreach ($this->fulfillmentProcessors as $processor) {
			if ($processor->supportsMode($fulfillmentMode)) {
				$fulfillmentProcessor = $processor;
				break;
			}
		}
		if ('pickup' === $fulfillmentMode && null === $fulfillmentProcessor) {
			return $this->json(['error' => 'In-store pickup is not enabled for this site.'], 422);
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;
		$customerGroupIds = [];
		if (null !== $userId) {
			$conn = $this->entityManager->getConnection();
			$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
			$rows = $conn->fetchFirstColumn(
				sprintf('SELECT m.group_id FROM %1$s.user_group_memberships m INNER JOIN %1$s.objects g ON g.id = m.group_id WHERE m.user_id = :userId AND g.site_id = :siteId', $qSchema),
				['userId' => $userId, 'siteId' => $siteId],
			);
			$customerGroupIds = array_map('intval', $rows);
		}

		$requestedTenders = [];
		if (is_array($data['tenders'] ?? null)) {
			foreach ($data['tenders'] as $t) {
				if (is_array($t)) {
					$requestedTenders[] = $t;
				}
			}
		}
		$rawVatId = is_string($data['vatId'] ?? null) ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($data['vatId']))) : '';
		$requestedVatId = '' !== $rawVatId ? substr($rawVatId, 0, 32) : null;
		$destination = ['country' => ''];
		if (is_array($data['shippingAddress'] ?? null) && is_string($data['shippingAddress']['country'] ?? null)) {
			$destination = [
				'country' => strtoupper(trim($data['shippingAddress']['country'])),
				'state' => is_string($data['shippingAddress']['state'] ?? null) ? trim($data['shippingAddress']['state']) : null,
				'postalCode' => is_string($data['shippingAddress']['postalCode'] ?? null) ? trim($data['shippingAddress']['postalCode']) : null,
				'city' => is_string($data['shippingAddress']['city'] ?? null) ? trim($data['shippingAddress']['city']) : null,
				'line1' => is_string($data['shippingAddress']['line1'] ?? null) ? trim($data['shippingAddress']['line1']) : null,
				'vatId' => $requestedVatId,
			];
		} elseif (null !== $requestedVatId) {
			$destination['vatId'] = $requestedVatId;
		}

		$rawGuestToken = null;
		$remainingDueMinor = 0;
		$appliedTenders = [];
		try {
			/** @var Order $order */
			$order = $this->entityManager->wrapInTransaction(function () use ($siteId, $cartId, $email, $userId, $customerGroupIds, $requestedTenders, $destination, $requestedVatId, $fulfillmentMode, $fulfillmentSelection, $fulfillmentProcessor, &$rawGuestToken, &$remainingDueMinor, &$appliedTenders): Order {
				$conn = $this->entityManager->getConnection();
				$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

				// Lock Cart with PESSIMISTIC_WRITE to prevent duplicate orders.
				// StoreSettings lock is deferred until AFTER external shipping/tax HTTP calls complete.
				/** @var Cart|null $lockedCart */
				$lockedCart = $this->entityManager->find(Cart::class, $cartId, LockMode::PESSIMISTIC_WRITE);
				if (null === $lockedCart) {
					throw new \DomainException('Active cart not found.');
				}

				$items = $this->cartService->getItems($lockedCart);
				if ([] === $items) {
					throw new \DomainException('Cart is empty.');
				}
				usort($items, static fn (CartItem $a, CartItem $b): int => $a->getVariantId() <=> $b->getVariantId());

				$settings = $this->settingsRepository->getOrCreateForSite($siteId);
				$currency = $settings->getBaseCurrency();

				$subtotalMinor = 0;
				$orderLineSnapshots = [];
				$priceableItems = [];

				// Batch-load all variants in a single query to avoid N+1 selects.
				$variantIds = array_values(array_unique(array_map(static fn (CartItem $i): int => $i->getVariantId(), $items)));
				$variantRows = $conn->fetchAllAssociative(
					sprintf('SELECT id, product_id, sku, price_minor, tax_class_code, weight_grams FROM %s.ecommerce_product_variants WHERE id IN (:ids) AND site_id = :siteId AND enabled = TRUE', $qSchema),
					['ids' => $variantIds, 'siteId' => $siteId],
					['ids' => ArrayParameterType::INTEGER],
				);
				$variantsById = [];
				foreach ($variantRows as $vRow) {
					$variantsById[(int) $vRow['id']] = $vRow;
				}

				foreach ($items as $item) {
					$variantRow = $variantsById[$item->getVariantId()] ?? null;
					if (null === $variantRow) {
						throw new \DomainException('One or more cart items are no longer available.');
					}
					$unitPriceMinor = (int) ($variantRow['price_minor'] ?? 0);
					$resolvedByCartLine = false;
					if (null !== $item->getId()) {
						foreach ($this->cartLinePriceResolvers as $lineResolver) {
							$lineResolved = $lineResolver->resolveCartItemUnitPrice($siteId, $cartId, $item->getId(), $item->getVariantId(), $item->getQuantity(), $currency);
							if (null !== $lineResolved) {
								$unitPriceMinor = $lineResolved->amountMinor;
								$resolvedByCartLine = true;
								break;
							}
						}
					}
					if (!$resolvedByCartLine) {
						foreach ($this->priceResolvers as $resolver) {
							$resolved = $resolver->resolveUnitPrice($siteId, $item->getVariantId(), $item->getQuantity(), $currency, $customerGroupIds);
							if (null !== $resolved) {
								$unitPriceMinor = $resolved->amountMinor;
								break;
							}
						}
					}
					$safeUnitPrice = max(0, $unitPriceMinor);
					$lineTotal = $safeUnitPrice * $item->getQuantity();
					$subtotalMinor += $lineTotal;
					$sku = is_string($variantRow['sku'] ?? null) ? $variantRow['sku'] : 'SKU-'.$item->getVariantId();
					$taxClassCode = is_string($variantRow['tax_class_code'] ?? null) && '' !== trim($variantRow['tax_class_code']) ? trim($variantRow['tax_class_code']) : 'standard';
					$orderLineSnapshots[] = [
						'orderItemId' => 0,
						'productId' => (int) ($variantRow['product_id'] ?? 0),
						'variantId' => $item->getVariantId(),
						'sku' => $sku,
						'title' => $sku,
						'quantity' => $item->getQuantity(),
						'unitPriceMinor' => $safeUnitPrice,
						'totalMinor' => $lineTotal,
					];
					$priceableItems[] = new PriceableLineItem(
						productId: (int) ($variantRow['product_id'] ?? 0),
						variantId: $item->getVariantId(),
						sku: $sku,
						quantity: $item->getQuantity(),
						unitPrice: Money::ofMinor($safeUnitPrice, $currency),
						lineTotal: Money::ofMinor($lineTotal, $currency),
						taxClassCode: $taxClassCode,
					);
				}

				$subtotalMoney = Money::ofMinor($subtotalMinor, $currency);
				$grandTotalMoney = $subtotalMoney;
				$taxMoney = Money::zero($currency);
				$vatReverseCharge = false;
				$taxCalculationRef = null;
				$taxProviderCode = null;
				$fulfillmentFee = Money::zero($currency);
				$fulfillmentFeeLabel = 'shipping' === $fulfillmentMode ? 'Shipping' : 'Pickup Fee';
				$effectiveVatId = $requestedVatId ?? $lockedCart->getCustomerVatId();
				$taxDestination = $destination;
				$taxDestination['vatId'] = $effectiveVatId;

				$snapshot = new PriceableCartSnapshot(
					siteId: $siteId,
					currencyCode: $currency,
					userId: $userId,
					customerGroupIds: $customerGroupIds,
					items: $priceableItems,
					subtotal: $subtotalMoney,
					shippingTotal: Money::zero($currency),
					appliedCouponCode: $lockedCart->getAppliedCouponCode(),
				);

				if (null !== $fulfillmentProcessor) {
					$quote = $fulfillmentProcessor->resolveQuoteAndTaxDestination($siteId, $snapshot, $fulfillmentSelection);
					$fulfillmentFee = $quote->fulfillmentFee;
					$fulfillmentFeeLabel = $quote->label;
					if ('' !== $quote->taxDestination['country']) {
						// Preserve vatId, city, and line1 when fulfillment returns a minimal destination array.
						$taxDestination = array_merge(
							array_filter([
								'city' => $destination['city'] ?? null,
								'line1' => $destination['line1'] ?? null,
								'vatId' => $effectiveVatId,
							], static fn (?string $v): bool => null !== $v && '' !== $v),
							$quote->taxDestination,
						);
						if (!isset($taxDestination['vatId']) && null !== $effectiveVatId) {
							$taxDestination['vatId'] = $effectiveVatId;
						}
					}
				}

				// Rebuild snapshot with resolved shippingTotal so live tax engines receive the authoritative fee.
				$snapshot = new PriceableCartSnapshot(
					siteId: $siteId,
					currencyCode: $currency,
					userId: $userId,
					customerGroupIds: $customerGroupIds,
					items: $priceableItems,
					subtotal: $subtotalMoney,
					shippingTotal: $fulfillmentFee,
					appliedCouponCode: $lockedCart->getAppliedCouponCode(),
				);

				$discountLines = [];
				$totalDiscountMinor = 0;
				foreach ($this->cartDiscountEvaluators as $evaluator) {
					foreach ($evaluator->evaluateCartDiscounts($siteId, $cartId, $snapshot) as $dLine) {
						if ($dLine->amountMinor <= 0) {
							continue;
						}
						$remainingCap = max(0, $subtotalMoney->amountMinor - $totalDiscountMinor);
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
				$discountMoney = Money::ofMinor($totalDiscountMinor, $currency);

				if (null !== $this->checkoutOrchestrator && '' !== $taxDestination['country']) {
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
					$grandTotalMoney = Money::ofMinor(max(0, $subtotalMoney->amountMinor - $discountMoney->amountMinor + $fulfillmentFee->amountMinor), $currency);
				}

				// Acquire StoreSettings write lock only now (after external HTTP calls) for race-free sequence allocation.
				if (null !== $settings->getId()) {
					$this->entityManager->lock($settings, LockMode::PESSIMISTIC_WRITE);
					$this->entityManager->refresh($settings);
				}

				$seq = $settings->getNextOrderSequence();
				$settings->setNextOrderSequence($seq + 1);
				$orderNumber = $settings->getOrderNumberPrefix().$seq;

				$createdOrder = new Order($siteId, $orderNumber, $email, $grandTotalMoney, $userId);
				$createdOrder->setFulfillmentMode($fulfillmentMode);
				$createdOrder->setSalesChannel('online');
				$createdOrder->setCustomerVatId($effectiveVatId);
				$createdOrder->setVatReverseCharge($vatReverseCharge);
				$createdOrder->setTaxCalculationRef($taxCalculationRef);
				$createdOrder->setTaxProviderCode($taxProviderCode);
				if ('shipping' === $fulfillmentMode) {
					$createdOrder->setShippingMethodCode(is_string($fulfillmentSelection['shippingMethodCode'] ?? null) ? $fulfillmentSelection['shippingMethodCode'] : null);
					if ([] !== $fulfillmentSelection['shippingAddress']) {
						$createdOrder->setShippingAddressJson($fulfillmentSelection['shippingAddress']);
					}
				} else {
					$createdOrder->setPickupLocationId(is_int($fulfillmentSelection['pickupLocationId'] ?? null) ? $fulfillmentSelection['pickupLocationId'] : null);
					$createdOrder->setPickupWindow(
						$fulfillmentSelection['pickupWindowStart'] instanceof \DateTimeImmutable ? $fulfillmentSelection['pickupWindowStart'] : null,
						$fulfillmentSelection['pickupWindowEnd'] instanceof \DateTimeImmutable ? $fulfillmentSelection['pickupWindowEnd'] : null,
					);
				}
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

				foreach ($this->orderPlacementHooks as $hook) {
					$hook->inOrderTransaction($siteId, $orderId, $cartId, $orderLineSnapshots);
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

				// Re-read authoritative locked cart fulfillment fields inside transaction.
				$lockedMode = $lockedCart->getFulfillmentMode();
				if ($lockedMode !== $fulfillmentMode) {
					throw new \DomainException('Cart fulfillment method changed during checkout. Please retry.');
				}

				if (null !== $fulfillmentProcessor) {
					$fulfillmentProcessor->processInTransaction(
						siteId: $siteId,
						orderId: $orderId,
						orderNumber: $orderNumber,
						cart: $snapshot,
						selection: $fulfillmentSelection,
						customerContext: ['email' => $email, 'userId' => $userId],
					);
				}

				$remainingDue = $grandTotalMoney;
				if ([] !== $requestedTenders && [] !== $this->checkoutTenders) {
					$tenderContext = new CheckoutTenderContext(
						siteId: $siteId,
						orderId: $orderId,
						orderNumber: $orderNumber,
						userId: $userId,
						customerEmail: $email,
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
					if ([] !== $appliedTenders) {
						if (null !== $this->orderStateMachine) {
							if ($this->orderStateMachine->can($createdOrder, 'submit_checkout')) {
								$this->orderStateMachine->apply($createdOrder, 'submit_checkout');
							}
							if (0 === $remainingDue->amountMinor && $this->orderStateMachine->can($createdOrder, 'confirm_payment')) {
								$this->orderStateMachine->apply($createdOrder, 'confirm_payment');
							}
						} else {
							$createdOrder->setState(0 === $remainingDue->amountMinor ? Order::STATE_PAID : Order::STATE_AWAITING_PAYMENT);
						}
					}
				}
				$remainingDueMinor = $remainingDue->amountMinor;

				foreach ($items as $item) {
					$this->entityManager->remove($item);
				}
				$lockedCart->setAppliedCouponCode(null);
				$this->entityManager->flush();

				return $createdOrder;
			});
		} catch (TaxCalculationUnavailableException $e) {
			return $this->json(['error' => 'tax_service_unavailable', 'message' => $e->getMessage()], 503);
		} catch (ShippingRateUnavailableException $e) {
			return $this->json(['error' => 'shipping_service_unavailable', 'message' => $e->getMessage()], 503);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		// Post-commit side effects: fulfillment notifications, hooks, audit & email dispatch only after transaction commits.
		if (null !== $fulfillmentProcessor) {
			$fulfillmentProcessor->postCommit($siteId, (int) $order->getId());
		}
		foreach ($this->orderPlacementHooks as $hook) {
			$hook->postCommitOrderPlaced($siteId, (int) $order->getId(), $cartId);
		}
		$this->auditRecorder->record(
			summary: sprintf('Placed order %s', $order->getOrderNumber()),
			action: 'ecom_order_placed',
			objectType: 'ecommerce_orders',
			objectId: $order->getId(),
			siteId: $siteId,
		);
		$this->messageBus->dispatch(new SendOrderEmailMessage(
			siteId: $siteId,
			orderId: (int) $order->getId(),
			templateKey: 'order_confirmation',
		));
		$this->eventDispatcher?->dispatch(new OrderPlacedEvent(
			siteId: $siteId,
			orderId: (int) $order->getId(),
			orderNumber: $order->getOrderNumber(),
			totalMinor: $order->getTotal()->amountMinor,
			currencyCode: $order->getTotal()->currencyCode,
			userId: $userId,
			cartId: $cartId,
			orderState: $order->getState(),
		));

		$payload = [
			'orderNumber' => $order->getOrderNumber(),
			'state' => $order->getState(),
			'grandTotalMinor' => $order->getTotal()->amountMinor,
			'remainingDueMinor' => $remainingDueMinor,
			'currencyCode' => $order->getTotal()->currencyCode,
			'appliedTenders' => $appliedTenders,
		];
		if (null !== $rawGuestToken) {
			$payload['guestOrderToken'] = $rawGuestToken;
		}

		$response = $this->json($payload, 201);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function resolveCart(int $siteId, Request $request): ?Cart
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			/** @var Cart|null $userCart */
			$userCart = $this->entityManager->getRepository(Cart::class)->findOneBy([
				'siteId' => $siteId,
				'userId' => (int) $user->getId(),
			]);

			return $userCart;
		}

		$token = $request->headers->get('X-Cart-Token') ?? $request->cookies->get(self::CART_COOKIE_NAME);
		if (!is_string($token) || '' === trim($token)) {
			return null;
		}

		/** @var Cart|null $cart */
		$cart = $this->entityManager->getRepository(Cart::class)->findOneBy([
			'siteId' => $siteId,
			'guestTokenHash' => hash('sha256', $token),
		]);

		return $cart;
	}

	private function isSameOriginSafe(Request $request): bool
	{
		if (null === $this->getUser() && null !== $request->headers->get('X-Cart-Token') && null === $request->cookies->get(self::CART_COOKIE_NAME)) {
			return true;
		}
		$secFetchSite = $request->headers->get('Sec-Fetch-Site');
		if (null !== $secFetchSite) {
			return in_array(strtolower($secFetchSite), ['same-origin', 'none'], true);
		}
		$origin = $request->headers->get('Origin');
		if (null !== $origin && '' !== $origin) {
			return strtolower(rtrim($origin, '/')) === strtolower($request->getSchemeAndHttpHost());
		}
		$referer = $request->headers->get('Referer');
		if (null !== $referer && '' !== $referer) {
			$uri = UriHelper::parseAbsoluteAuthorityUrl($referer);
			if (null !== $uri && null !== $uri->getAsciiHost()) {
				$port = $uri->getPort();
				$refOrigin = $uri->getScheme().'://'.$uri->getAsciiHost().(null !== $port ? ':'.$port : '');

				return strtolower($refOrigin) === strtolower($request->getSchemeAndHttpHost());
			}
		}

		// Fail closed on cookie-authenticated mutations lacking Sec-Fetch-Site, Origin, and Referer.
		return null === $this->getUser() && null === $request->cookies->get(self::CART_COOKIE_NAME);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
