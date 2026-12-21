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
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCheckout\Service\OrderCreationService;
use iikiti\Extension\EcommerceCheckout\Service\PriceableCartSnapshot;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountEvaluatorInterface;
use iikiti\Extension\EcommerceCore\Contract\CartLinePriceResolverInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutGateResult;
use iikiti\Extension\EcommerceCore\Contract\CheckoutPreOrderGateInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContext;
use iikiti\Extension\EcommerceCore\Contract\FulfillmentOptionProviderInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderFulfillmentProcessorInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementContext;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableLineItem;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Exception\ShippingRateUnavailableException;
use iikiti\Extension\EcommerceCore\Exception\TaxCalculationUnavailableException;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use iikiti\Extension\EcommerceCore\Service\CustomerPricingContextResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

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

	/** @var list<CheckoutPreOrderGateInterface> */
	private array $preOrderGates = [];

	/**
	 * @param iterable<PriceResolverInterface>             $priceResolvers
	 * @param iterable<CheckoutTenderInterface>            $checkoutTenders
	 * @param iterable<FulfillmentOptionProviderInterface> $fulfillmentProviders
	 * @param iterable<OrderFulfillmentProcessorInterface> $fulfillmentProcessors
	 * @param iterable<CartDiscountEvaluatorInterface>     $cartDiscountEvaluators
	 * @param iterable<OrderPlacementHookInterface>        $orderPlacementHooks
	 * @param iterable<CartLinePriceResolverInterface>     $cartLinePriceResolvers
	 * @param iterable<CheckoutPreOrderGateInterface>      $preOrderGates
	 */
	public function __construct(
		private readonly CartService $cartService,
		private readonly EntityManagerInterface $entityManager,
		private readonly StoreSettingsRepository $settingsRepository,
		#[Autowire(service: 'limiter.ecommerce_checkout_submit')]
		private readonly RateLimiterFactory $checkoutSubmitLimiter,
		#[AutowireIterator('iikiti.ecommerce.price_resolver')]
		iterable $priceResolvers = [],
		#[AutowireIterator('iikiti.ecommerce.checkout_tender')]
		iterable $checkoutTenders = [],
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
		private readonly ?CustomerPricingContextResolver $pricingContextResolver = null,
		private readonly ?OrderCreationService $orderCreationService = null,
		#[AutowireIterator('iikiti.ecommerce.checkout_pre_order_gate')]
		iterable $preOrderGates = [],
		private readonly ?AuditRecorder $auditRecorder = null,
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
		foreach ($preOrderGates as $gate) {
			$this->preOrderGates[] = $gate;
		}
		usort($this->preOrderGates, static fn (CheckoutPreOrderGateInterface $a, CheckoutPreOrderGateInterface $b): int => $b->getPriority() <=> $a->getPriority());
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
			$user = $this->getUser();
			$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : $cart->getUserId();
			$customerGroupIds = null !== $this->pricingContextResolver ?
				$this->pricingContextResolver->resolve($siteId, $userId)->userGroupIds :
				[];
			$snapshot = new PriceableCartSnapshot(
				siteId: $siteId,
				currencyCode: $settings->getBaseCurrency(),
				userId: $userId,
				customerGroupIds: $customerGroupIds,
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
		$isAuthenticated = null !== $userId;
		$pricingContext = null !== $this->pricingContextResolver ?
			$this->pricingContextResolver->resolve($siteId, $userId) :
			new CustomerPricingContext(siteId: $siteId, userId: $userId, isAuthenticated: $isAuthenticated);
		$customerGroupIds = $pricingContext->userGroupIds;
		$paymentMethod = is_string($data['paymentMethod'] ?? null) ? trim($data['paymentMethod']) : 'standard';
		$poNumber = is_string($data['poNumber'] ?? null) ? trim($data['poNumber']) : null;
		$customerPhone = is_string($data['phone'] ?? null) ? trim($data['phone']) : null;
		$requestPayload = $data;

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
		$gateResponse = null;
		$creationResult = null;
		$mergedMeta = [];
		try {
			/** @var Order|null $order */
			$order = $this->entityManager->wrapInTransaction(function () use ($siteId, $cartId, $email, $customerPhone, $userId, $isAuthenticated, $pricingContext, $paymentMethod, $poNumber, $requestPayload, $requestedTenders, $destination, $requestedVatId, $fulfillmentMode, $fulfillmentSelection, $fulfillmentProcessor, &$rawGuestToken, &$remainingDueMinor, &$appliedTenders, &$gateResponse, &$creationResult, &$mergedMeta): ?Order {
				$conn = $this->entityManager->getConnection();
				$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

				// Step 1 of Global Lock Ordering Invariant: lock Cart with PESSIMISTIC_WRITE.
				/** @var Cart|null $lockedCart */
				$lockedCart = $this->entityManager->find(Cart::class, $cartId, LockMode::PESSIMISTIC_WRITE);
				if (null === $lockedCart) {
					throw new \DomainException('Active cart not found.');
				}
				if ($lockedCart->getFulfillmentMode() !== $fulfillmentMode) {
					throw new \DomainException('Cart fulfillment method changed during checkout. Please retry.');
				}

				$items = $this->cartService->getItems($lockedCart);
				if ([] === $items) {
					throw new \DomainException('Cart is empty.');
				}
				usort($items, static fn (CartItem $a, CartItem $b): int => $a->getVariantId() <=> $b->getVariantId());

				$settings = $this->settingsRepository->getOrCreateForSite($siteId);
				$currency = $settings->getBaseCurrency();

				$variantIds = array_values(array_unique(array_map(static fn (CartItem $i): int => $i->getVariantId(), $items)));
				$loaded = null !== $this->orderCreationService ?
					$this->orderCreationService->batchLoadVariantsAndTerms($siteId, $variantIds) :
					['variantsById' => [], 'termsByProductId' => []];
				$variantsById = $loaded['variantsById'];
				$termsByProductId = $loaded['termsByProductId'];
				if ([] === $variantsById && null === $this->orderCreationService) {
					$variantRows = $conn->fetchAllAssociative(
						sprintf('SELECT id, product_id, sku, title, price_minor, tax_class_code, weight_grams FROM %s.ecommerce_product_variants WHERE id IN (:ids) AND site_id = :siteId AND enabled = TRUE ORDER BY id ASC', $qSchema),
						['ids' => $variantIds, 'siteId' => $siteId],
						['ids' => ArrayParameterType::INTEGER],
					);
					foreach ($variantRows as $vRow) {
						$variantsById[(int) $vRow['id']] = $vRow;
					}
				}

				$subtotalMinor = 0;
				$totalQty = 0;
				$productIds = [];
				$allTermIds = [];
				$priceListOrAccountDiscountApplied = false;
				$lines = [];
				$priceableItems = [];

				foreach ($items as $item) {
					$variantRow = $variantsById[$item->getVariantId()] ?? null;
					if (null === $variantRow) {
						throw new \DomainException('One or more cart items are no longer available.');
					}
					$productId = (int) ($variantRow['product_id'] ?? 0);
					$baseUnitPriceMinor = (int) ($variantRow['price_minor'] ?? 0);
					$termIds = $termsByProductId[$productId] ?? [];
					$unitPriceMinor = $baseUnitPriceMinor;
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
						if (null !== $this->orderCreationService) {
							$res = $this->orderCreationService->resolveUnitPrice(
								siteId: $siteId,
								variantId: $item->getVariantId(),
								quantity: $item->getQuantity(),
								currencyCode: $currency,
								baseUnitPriceMinor: $baseUnitPriceMinor,
								pricingContext: $pricingContext,
								productId: $productId > 0 ? $productId : null,
								taxonomyTermIds: $termIds,
								lineSubtotalMinor: max(0, $baseUnitPriceMinor) * $item->getQuantity(),
							);
							$unitPriceMinor = $res['unitPriceMinor'];
							if ($res['discountApplied']) {
								$priceListOrAccountDiscountApplied = true;
							}
						} else {
							foreach ($this->priceResolvers as $resolver) {
								$resolved = $resolver->resolveUnitPrice($siteId, $item->getVariantId(), $item->getQuantity(), $currency, $pricingContext->userGroupIds);
								if (null !== $resolved) {
									$unitPriceMinor = $resolved->amountMinor;
									if ($resolved->amountMinor < $baseUnitPriceMinor) {
										$priceListOrAccountDiscountApplied = true;
									}
									break;
								}
							}
						}
					}
					$safeUnitPrice = max(0, $unitPriceMinor);
					$lineTotal = $safeUnitPrice * $item->getQuantity();
					$subtotalMinor += $lineTotal;
					$totalQty += $item->getQuantity();
					if ($productId > 0) {
						$productIds[$productId] = $productId;
					}
					foreach ($termIds as $tid) {
						$allTermIds[$tid] = $tid;
					}
					$sku = is_string($variantRow['sku'] ?? null) ? $variantRow['sku'] : 'SKU-'.$item->getVariantId();
					$title = is_string($variantRow['title'] ?? null) && '' !== trim($variantRow['title']) ? $variantRow['title'] : $sku;
					$taxClassCode = is_string($variantRow['tax_class_code'] ?? null) && '' !== trim($variantRow['tax_class_code']) ? trim($variantRow['tax_class_code']) : 'standard';
					$lines[] = [
						'variantId' => $item->getVariantId(),
						'productId' => $productId,
						'sku' => $sku,
						'title' => $title,
						'quantity' => $item->getQuantity(),
						'unitPriceMinor' => $safeUnitPrice,
						'totalMinor' => $lineTotal,
						'taxClassCode' => $taxClassCode,
						'taxonomyTermIds' => $termIds,
					];
					$priceableItems[] = new PriceableLineItem(
						productId: $productId,
						variantId: $item->getVariantId(),
						sku: $sku,
						quantity: $item->getQuantity(),
						unitPrice: Money::ofMinor($safeUnitPrice, $currency),
						lineTotal: Money::ofMinor($lineTotal, $currency),
						taxClassCode: $taxClassCode,
						taxonTermIds: $termIds,
					);
				}

				$subtotalMoney = Money::ofMinor($subtotalMinor, $currency);
				$fulfillmentFee = Money::zero($currency);
				$fulfillmentFeeLabel = 'shipping' === $fulfillmentMode ? 'Shipping' : 'Pickup Fee';
				$effectiveVatId = $requestedVatId ?? $lockedCart->getCustomerVatId();
				$taxDestination = $destination;
				$taxDestination['vatId'] = $effectiveVatId;

				$snapshot = new PriceableCartSnapshot(
					siteId: $siteId,
					currencyCode: $currency,
					userId: $userId,
					customerGroupIds: $pricingContext->userGroupIds,
					items: $priceableItems,
					subtotal: $subtotalMoney,
					shippingTotal: Money::zero($currency),
					appliedCouponCode: $lockedCart->getAppliedCouponCode(),
				);

				// Step 2: external shipping/tax quote calls BEFORE StoreSettings/Company/Sequence locks.
				if (null !== $fulfillmentProcessor) {
					$quote = $fulfillmentProcessor->resolveQuoteAndTaxDestination($siteId, $snapshot, $fulfillmentSelection);
					$fulfillmentFee = $quote->fulfillmentFee;
					$fulfillmentFeeLabel = $quote->label;
					if ('' !== $quote->taxDestination['country']) {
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

				// Run CheckoutPreOrderGateInterface BEFORE Order creation or inventory reservation.
				if ([] !== $this->preOrderGates) {
					$gateCtx = new OrderPlacementContext(
						siteId: $siteId,
						orderId: 0,
						orderNumber: '',
						cartId: $cartId,
						userId: $userId,
						isAuthenticated: $isAuthenticated,
						customerEmail: $email,
						customerPhone: $customerPhone,
						pricingContext: $pricingContext,
						appliedCouponCode: $lockedCart->getAppliedCouponCode(),
						currencyCode: $currency,
						subtotalMinor: $subtotalMinor,
						totalItemQuantity: $totalQty,
						productIds: array_values($productIds),
						taxonomyTermIds: array_values($allTermIds),
						priceListOrAccountDiscountApplied: $priceListOrAccountDiscountApplied,
						orderLineSnapshots: array_map(static fn (array $l): array => [
							'orderItemId' => 0,
							'productId' => $l['productId'],
							'variantId' => $l['variantId'],
							'sku' => $l['sku'],
							'title' => $l['title'],
							'quantity' => $l['quantity'],
							'unitPriceMinor' => $l['unitPriceMinor'],
							'totalMinor' => $l['totalMinor'],
						], $lines),
						metadata: [
							'paymentMethod' => $paymentMethod,
							'poNumber' => $poNumber,
							'fulfillmentMode' => $fulfillmentMode,
							'fulfillmentSelection' => $fulfillmentSelection,
							'shippingFeeMinor' => $fulfillmentFee->amountMinor,
							'shippingFeeLabel' => $fulfillmentFeeLabel,
							'destination' => $taxDestination,
							'vatId' => $effectiveVatId,
						],
					);
					foreach ($this->preOrderGates as $gate) {
						$gateResult = $gate->evaluate($gateCtx, $requestPayload);
						if (CheckoutGateResult::DECISION_ALLOW !== $gateResult->decision) {
							$gateResponse = $gateResult;

							return null;
						}
					}
				}

				if (null !== $this->orderCreationService) {
					$creationResult = $this->orderCreationService->createOrderInTransaction(
						siteId: $siteId,
						cartId: $cartId,
						userId: $userId,
						isAuthenticated: $isAuthenticated,
						customerEmail: $email,
						customerPhone: $customerPhone,
						pricingContext: $pricingContext,
						lines: $lines,
						currency: $currency,
						fulfillmentFee: $fulfillmentFee,
						fulfillmentFeeLabel: $fulfillmentFeeLabel,
						fulfillmentMode: $fulfillmentMode,
						fulfillmentSelection: $fulfillmentSelection,
						fulfillmentProcessor: $fulfillmentProcessor,
						destination: $taxDestination,
						effectiveVatId: $effectiveVatId,
						appliedCouponCode: $lockedCart->getAppliedCouponCode(),
						priceListOrAccountDiscountApplied: $priceListOrAccountDiscountApplied,
						requestedTenders: $requestedTenders,
						salesChannel: 'online',
						paymentMethod: $paymentMethod,
						metadata: [
							'poNumber' => $poNumber,
						],
					);
					$rawGuestToken = $creationResult['rawGuestToken'];
					$remainingDueMinor = $creationResult['remainingDueMinor'];
					$appliedTenders = $creationResult['appliedTenders'];
					$mergedMeta = $creationResult['mergedMeta'];

					foreach ($items as $item) {
						$this->entityManager->remove($item);
					}
					$lockedCart->setAppliedCouponCode(null);
					$this->entityManager->flush();

					return $creationResult['order'];
				}

				throw new \RuntimeException('OrderCreationService is required.');
			});
		} catch (TaxCalculationUnavailableException $e) {
			return $this->json(['error' => 'tax_service_unavailable', 'message' => $e->getMessage()], 503);
		} catch (ShippingRateUnavailableException $e) {
			return $this->json(['error' => 'shipping_service_unavailable', 'message' => $e->getMessage()], 503);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		if (null !== $gateResponse) {
			if (CheckoutGateResult::DECISION_HOLD_PENDING_APPROVAL === $gateResponse->decision && null !== $this->auditRecorder) {
				$approvalId = is_int($gateResponse->payload['approvalId'] ?? null) ? $gateResponse->payload['approvalId'] : null;
				$this->auditRecorder->record(
					summary: sprintf('Created B2B purchase approval request%s for checkout hold', null !== $approvalId ? ' #'.$approvalId : ''),
					action: 'ecom_b2b_approval_created',
					objectType: 'ecommerce_b2b_approval_requests',
					objectId: $approvalId,
					actorType: null !== $userId ? 'user' : 'guest',
					siteId: $siteId,
				);
			}
			$body = array_merge($gateResponse->payload, [
				'status' => $gateResponse->decision,
				'error' => $gateResponse->errorCode,
				'message' => $gateResponse->message,
			]);
			$resp = $this->json($body, $gateResponse->httpStatus);
			$resp->headers->set('Cache-Control', 'private, no-store');

			return $resp;
		}

		if (null === $order || null === $creationResult) {
			return $this->json(['error' => 'Order could not be created.'], 500);
		}

		$this->orderCreationService?->dispatchPostCommit($creationResult, $fulfillmentProcessor);

		$payload = [
			'orderNumber' => $order->getOrderNumber(),
			'state' => $order->getState(),
			'grandTotalMinor' => $order->getTotal()->amountMinor,
			'remainingDueMinor' => $remainingDueMinor,
			'currencyCode' => $order->getTotal()->currencyCode,
			'appliedTenders' => $appliedTenders,
		];
		foreach (['invoiceNumber', 'dueAt', 'poNumber', 'paymentTermsDays'] as $b2bField) {
			if (array_key_exists($b2bField, $mergedMeta)) {
				$payload[$b2bField] = $mergedMeta[$b2bField];
			}
		}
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
