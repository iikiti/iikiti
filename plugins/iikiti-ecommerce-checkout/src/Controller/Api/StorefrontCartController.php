<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Entity\CartItem;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCore\Contract\ContextAwarePriceResolverInterface;
use iikiti\Extension\EcommerceCore\Contract\LineItemPricingContext;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Service\CustomerPricingContextResolver;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;
use iikiti\Extension\EcommercePromotions\Service\CouponEligibilityEvaluator;
use iikiti\Extension\EcommercePromotions\Service\CouponEvaluationContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/cart')]
final class StorefrontCartController extends AbstractController
{
	private const CART_COOKIE_NAME = 'iikiti_cart';

	/** @var list<PriceResolverInterface> */
	private array $priceResolvers = [];

	/** @var list<ContextAwarePriceResolverInterface> */
	private array $contextualPriceResolvers = [];

	/**
	 * @param iterable<PriceResolverInterface>             $priceResolvers
	 * @param iterable<ContextAwarePriceResolverInterface> $contextualPriceResolvers
	 */
	public function __construct(
		private readonly CartService $cartService,
		private readonly EntityManagerInterface $entityManager,
		#[Autowire(service: 'limiter.ecommerce_cart_write')]
		private readonly RateLimiterFactory $cartWriteLimiter,
		#[Autowire(service: 'limiter.ecommerce_coupon_apply')]
		private readonly RateLimiterFactory $couponApplyLimiter,
		#[AutowireIterator('iikiti.ecommerce.price_resolver')]
		iterable $priceResolvers = [],
		private readonly ?CustomerPricingContextResolver $pricingContextResolver = null,
		private readonly ?StoreSettingsRepository $settingsRepository = null,
		#[AutowireIterator('iikiti.ecommerce.context_aware_price_resolver')]
		iterable $contextualPriceResolvers = [],
		private readonly ?CouponEligibilityEvaluator $couponEligibilityEvaluator = null,
	) {
		foreach ($priceResolvers as $resolver) {
			$this->priceResolvers[] = $resolver;
		}
		usort($this->priceResolvers, static fn (PriceResolverInterface $a, PriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($contextualPriceResolvers as $ctxResolver) {
			$this->contextualPriceResolvers[] = $ctxResolver;
		}
		usort($this->contextualPriceResolvers, static fn (ContextAwarePriceResolverInterface $a, ContextAwarePriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
	}

	#[Route('', name: 'api_ecommerce_v1_cart_get', methods: ['GET'])]
	public function getCart(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$cart = $this->resolveCart($siteId, $request);
		if (null === $cart) {
			$response = $this->json(['items' => [], 'appliedCoupon' => null]);
			$response->headers->set('Cache-Control', 'private, no-store');

			return $response;
		}

		$response = $this->json($this->serializeCart($cart));
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/items', name: 'api_ecommerce_v1_cart_add_item', methods: ['POST'])]
	public function addItem(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin cart mutation rejected.'], 403);
		}
		$user = $this->getUser();
		$isAuthenticated = $user instanceof User && null !== $user->getId();
		$settings = $this->settingsRepository?->findForSite($siteId);
		if (!$isAuthenticated && true === $settings?->isHideAddToCartFromGuests()) {
			return $this->json(['error' => 'Authentication is required to add items to the cart.'], 403);
		}
		if (!$this->cartWriteLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			$data = $request->request->all();
		}

		$variantId = isset($data['variantId']) && is_numeric($data['variantId']) ? (int) $data['variantId'] : 0;
		$quantity = isset($data['quantity']) && is_numeric($data['quantity']) ? (int) $data['quantity'] : 0;
		if ($variantId <= 0 || $quantity < 1 || $quantity > CartService::MAX_ITEM_QUANTITY) {
			return $this->json(['error' => 'variantId and positive quantity within limit are required.'], 422);
		}

		// Always resolve unit price server-side; never trust client-supplied prices.
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$variantRow = $conn->fetchAssociative(
			sprintf('SELECT product_id, price_minor, currency_code FROM %s.ecommerce_product_variants WHERE id = :id AND site_id = :siteId AND enabled = TRUE', $qSchema),
			['id' => $variantId, 'siteId' => $siteId],
		);
		if (false === $variantRow) {
			return $this->json(['error' => 'Product variant not found.'], 404);
		}

		$productId = (int) ($variantRow['product_id'] ?? 0);
		$currencyCode = is_string($variantRow['currency_code'] ?? null) ? $variantRow['currency_code'] : 'USD';
		$basePriceMinor = (int) ($variantRow['price_minor'] ?? 0);
		$unitPriceMinor = $basePriceMinor;
		$pricingContext = null !== $this->pricingContextResolver ?
			$this->pricingContextResolver->resolve($siteId, $isAuthenticated ? (int) $user->getId() : null) :
			null;
		$customerGroupIds = null !== $pricingContext ? $pricingContext->userGroupIds : [];

		$taxonomyTermIds = [];
		if ($productId > 0) {
			/** @var list<int|string> $termRows */
			$termRows = $conn->fetchFirstColumn(
				sprintf('SELECT term_id FROM %s.object_taxonomy_terms WHERE object_id = :objId', $qSchema),
				['objId' => $productId],
			);
			$taxonomyTermIds = array_map(static fn (int|string $id): int => (int) $id, $termRows);
		}

		[$cart, $newGuestToken] = $this->resolveOrCreateCart($siteId, $request);
		$effectiveQty = $quantity;
		$existingItem = $this->entityManager->getRepository(CartItem::class)->findOneBy([
			'cartId' => $cart->getId(),
			'variantId' => $variantId,
		]);
		if ($existingItem instanceof CartItem) {
			$effectiveQty += $existingItem->getQuantity();
		}
		if ($effectiveQty > CartService::MAX_ITEM_QUANTITY) {
			return $this->json(['error' => sprintf('Quantity cannot exceed %d per line item.', CartService::MAX_ITEM_QUANTITY)], 422);
		}

		$resolved = false;
		if (null !== $pricingContext && [] !== $this->contextualPriceResolvers) {
			$lineCtx = new LineItemPricingContext(
				siteId: $siteId,
				variantId: $variantId,
				quantity: $effectiveQty,
				currencyCode: $currencyCode,
				baseUnitPrice: Money::ofMinor(max(0, $basePriceMinor), $currencyCode),
				customerContext: $pricingContext,
				productId: $productId > 0 ? $productId : null,
				taxonomyTermIds: $taxonomyTermIds,
				lineSubtotalMinor: max(0, $basePriceMinor) * $effectiveQty,
			);
			foreach ($this->contextualPriceResolvers as $ctxResolver) {
				$candidate = $ctxResolver->resolveContextualUnitPrice($lineCtx);
				if (null !== $candidate) {
					$unitPriceMinor = $candidate->amountMinor;
					$resolved = true;
					break;
				}
			}
		}
		if (!$resolved) {
			foreach ($this->priceResolvers as $resolver) {
				$candidate = $resolver->resolveUnitPrice($siteId, $variantId, $effectiveQty, $currencyCode, $customerGroupIds);
				if (null !== $candidate) {
					$unitPriceMinor = $candidate->amountMinor;
					break;
				}
			}
		}

		$this->cartService->addItem($cart, $variantId, $quantity, max(0, $unitPriceMinor));

		$response = $this->json($this->serializeCart($cart), 201);
		$response->headers->set('Cache-Control', 'private, no-store');
		if (null !== $newGuestToken) {
			$response->headers->setCookie(Cookie::create(
				name: self::CART_COOKIE_NAME,
				value: $newGuestToken,
				expire: time() + (14 * 86400),
				path: '/',
				secure: $request->isSecure(),
				httpOnly: true,
				sameSite: Cookie::SAMESITE_LAX,
			));
		}

		return $response;
	}

	#[Route('/fulfillment', name: 'api_ecommerce_v1_cart_set_fulfillment', methods: ['PUT'])]
	public function setFulfillment(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin cart mutation rejected.'], 403);
		}
		if (!$this->cartWriteLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$mode = isset($data['fulfillmentMode']) && is_string($data['fulfillmentMode']) ? trim($data['fulfillmentMode']) : '';
		if (!in_array($mode, ['shipping', 'pickup'], true)) {
			return $this->json(['error' => 'fulfillmentMode must be "shipping" or "pickup".'], 422);
		}

		$cart = $this->resolveCart($siteId, $request);
		if (null === $cart) {
			return $this->json(['error' => 'Active cart not found.'], 404);
		}

		$cart->setFulfillmentMode($mode);
		if ('shipping' === $mode) {
			$methodCode = isset($data['shippingMethodCode']) && is_string($data['shippingMethodCode']) ? trim($data['shippingMethodCode']) : null;
			$cart->setShippingMethodCode($methodCode);
			$cart->setPickupLocationId(null);
			$cart->setPickupWindow(null, null);
		} else {
			$locationId = isset($data['pickupLocationId']) && is_numeric($data['pickupLocationId']) ? (int) $data['pickupLocationId'] : 0;
			if ($locationId <= 0) {
				return $this->json(['error' => 'pickupLocationId is required for pickup fulfillment.'], 422);
			}
			$windowStart = null;
			$windowEnd = null;
			if (isset($data['pickupWindowStart'], $data['pickupWindowEnd']) && is_string($data['pickupWindowStart']) && is_string($data['pickupWindowEnd'])) {
				try {
					$windowStart = new \DateTimeImmutable(trim($data['pickupWindowStart']));
					$windowEnd = new \DateTimeImmutable(trim($data['pickupWindowEnd']));
				} catch (\Throwable) {
					return $this->json(['error' => 'pickupWindowStart and pickupWindowEnd must be valid ISO-8601 timestamps.'], 422);
				}
				if ($windowEnd <= $windowStart) {
					return $this->json(['error' => 'pickupWindowEnd must be strictly after pickupWindowStart.'], 422);
				}
			}
			$cart->setShippingMethodCode(null);
			$cart->setPickupLocationId($locationId);
			$cart->setPickupWindow($windowStart, $windowEnd);
		}

		$this->entityManager->flush();

		$response = $this->json($this->serializeCart($cart));
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/coupons', name: 'api_ecommerce_v1_cart_apply_coupon', methods: ['POST'])]
	public function applyCoupon(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin cart mutation rejected.'], 403);
		}
		if (!$this->couponApplyLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$code = is_array($data) && is_string($data['code'] ?? null) ? strtoupper(trim($data['code'])) : '';
		if ('' === $code || strlen($code) > 64) {
			return $this->json(['error' => 'Coupon code is invalid or not eligible.'], 422);
		}

		// Fail-closed coupon existence/date/usage check before attaching to cart.
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$eligibleCount = (int) $conn->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.ecommerce_coupons WHERE site_id = :siteId AND code_normalized = :code AND enabled = TRUE AND (starts_at IS NULL OR starts_at <= :now) AND (expires_at IS NULL OR expires_at >= :now) AND (max_uses IS NULL OR used_count < max_uses)', $qSchema),
			['siteId' => $siteId, 'code' => $code, 'now' => $now],
		);
		if ($eligibleCount < 1) {
			return $this->json(['error' => 'Coupon code is invalid or not eligible.'], 422);
		}

		[$cart, $newGuestToken] = $this->resolveOrCreateCart($siteId, $request);

		// Enforce identity / user_group / account_type eligibility on apply (uniform 422 avoids oracle leaks).
		if (null !== $this->couponEligibilityEvaluator) {
			/** @var CouponCode|null $couponEntity */
			$couponEntity = $this->entityManager->getRepository(CouponCode::class)->findOneBy([
				'siteId' => $siteId,
				'codeNormalized' => CouponCode::normalizeCode($code),
			]);
			if ($couponEntity instanceof CouponCode) {
				$user = $this->getUser();
				$isAuth = $user instanceof User && null !== $user->getId();
				$userId = $isAuth ? (int) $user->getId() : null;
				$pricingCtx = null !== $this->pricingContextResolver ?
					$this->pricingContextResolver->resolve($siteId, $userId) :
					null;
				$items = $this->cartService->getItems($cart);
				$subtotal = 0;
				$qty = 0;
				foreach ($items as $ci) {
					$subtotal += $ci->getUnitPriceMinor() * $ci->getQuantity();
					$qty += $ci->getQuantity();
				}
				$emails = $isAuth ? ($user->getEmails() ?? []) : [];
				$firstEmail = is_string($emails[0] ?? null) ? $emails[0] : null;
				$evalCtx = new CouponEvaluationContext(
					siteId: $siteId,
					isAuthenticated: $isAuth,
					userId: $userId,
					userGroupIds: null !== $pricingCtx ? $pricingCtx->userGroupIds : [],
					email: $firstEmail,
					phone: null,
					cartSubtotalMinor: $subtotal,
					totalItemQuantity: $qty,
					now: new \DateTimeImmutable(),
					accountTypeId: $pricingCtx?->accountTypeId,
				);
				if ((null !== $pricingCtx && !$pricingCtx->allowCoupons) || !$this->couponEligibilityEvaluator->isEligible($couponEntity, $evalCtx)) {
					return $this->json(['error' => 'Coupon code is invalid or not eligible.'], 422);
				}
			}
		}

		$cart->setAppliedCouponCode($code);
		$this->entityManager->flush();

		$response = $this->json($this->serializeCart($cart));
		$response->headers->set('Cache-Control', 'private, no-store');
		if (null !== $newGuestToken) {
			$response->headers->setCookie(Cookie::create(
				name: self::CART_COOKIE_NAME,
				value: $newGuestToken,
				expire: time() + (14 * 86400),
				path: '/',
				secure: $request->isSecure(),
				httpOnly: true,
				sameSite: Cookie::SAMESITE_LAX,
			));
		}

		return $response;
	}

	#[Route('/coupons', name: 'api_ecommerce_v1_cart_remove_coupon', methods: ['DELETE'])]
	public function removeCoupon(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin cart mutation rejected.'], 403);
		}

		$cart = $this->resolveCart($siteId, $request);
		if (null !== $cart) {
			$cart->setAppliedCouponCode(null);
			$this->entityManager->flush();
		}

		return $this->json(['appliedCoupon' => null]);
	}

	private function isSameOriginSafe(Request $request): bool
	{
		// Header-token API clients (X-Cart-Token without session or cart cookie) are not vulnerable to cookie CSRF.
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

	private function resolveCart(int $siteId, Request $request): ?Cart
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			/** @var Cart|null $userCart */
			$userCart = $this->entityManager->getRepository(Cart::class)->findOneBy([
				'siteId' => $siteId,
				'userId' => $user->getId(),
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

	/**
	 * @return array{0: Cart, 1: string|null}
	 */
	private function resolveOrCreateCart(int $siteId, Request $request): array
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			return [$this->cartService->getOrCreateUserCart($siteId, (int) $user->getId()), null];
		}

		$token = $request->headers->get('X-Cart-Token') ?? $request->cookies->get(self::CART_COOKIE_NAME);
		$newToken = null;
		if (!is_string($token) || '' === trim($token)) {
			$token = bin2hex(random_bytes(24));
			$newToken = $token;
		}

		return [$this->cartService->getOrCreateGuestCart($siteId, $token), $newToken];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeCart(Cart $cart): array
	{
		$items = $this->cartService->getItems($cart);
		$couponCode = $cart->getAppliedCouponCode();
		$user = $this->getUser();
		$isAuthenticated = $user instanceof User && null !== $user->getId();
		$userId = $isAuthenticated ? (int) $user->getId() : null;
		$siteId = $cart->getSiteId();
		$settings = $this->settingsRepository?->findForSite($siteId);
		$hidePrices = !$isAuthenticated && true === $settings?->isHidePricesFromGuests();

		$pricingContext = null !== $this->pricingContextResolver ?
			$this->pricingContextResolver->resolve($siteId, $userId) :
			null;
		$serializedItems = [];
		foreach ($items as $item) {
			if ($hidePrices) {
				$serializedItems[] = [
					'id' => $item->getId(),
					'variantId' => $item->getVariantId(),
					'quantity' => $item->getQuantity(),
					'priceHidden' => true,
				];
				continue;
			}
			$unitPriceMinor = $item->getUnitPriceMinor();
			if (null !== $pricingContext && [] !== $this->contextualPriceResolvers) {
				$conn = $this->entityManager->getConnection();
				$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
				$vr = $conn->fetchAssociative(
					sprintf('SELECT product_id, price_minor FROM %s.ecommerce_product_variants WHERE id = :id AND site_id = :siteId AND enabled = TRUE', $qSchema),
					['id' => $item->getVariantId(), 'siteId' => $siteId],
				);
				if (false !== $vr) {
					$baseMinor = (int) ($vr['price_minor'] ?? $unitPriceMinor);
					$pid = (int) ($vr['product_id'] ?? 0);
					$lineCtx = new LineItemPricingContext(
						siteId: $siteId,
						variantId: $item->getVariantId(),
						quantity: $item->getQuantity(),
						currencyCode: $cart->getCurrencyCode(),
						baseUnitPrice: Money::ofMinor(max(0, $baseMinor), $cart->getCurrencyCode()),
						customerContext: $pricingContext,
						productId: $pid > 0 ? $pid : null,
						lineSubtotalMinor: max(0, $baseMinor) * $item->getQuantity(),
					);
					$resolved = null;
					foreach ($this->contextualPriceResolvers as $ctxResolver) {
						$candidate = $ctxResolver->resolveContextualUnitPrice($lineCtx);
						if (null !== $candidate) {
							$resolved = $candidate->amountMinor;
							break;
						}
					}
					$unitPriceMinor = $resolved ?? $baseMinor;
				}
			}
			$serializedItems[] = [
				'id' => $item->getId(),
				'variantId' => $item->getVariantId(),
				'quantity' => $item->getQuantity(),
				'unitPriceMinor' => max(0, $unitPriceMinor),
				'priceHidden' => false,
			];
		}

		return [
			'currencyCode' => $cart->getCurrencyCode(),
			'priceHidden' => $hidePrices,
			'appliedCoupon' => null !== $couponCode ? ['code' => $couponCode, 'label' => $couponCode, 'discountAmount' => 0] : null,
			'fulfillmentMode' => $cart->getFulfillmentMode(),
			'shippingMethodCode' => $cart->getShippingMethodCode(),
			'pickupLocationId' => $cart->getPickupLocationId(),
			'pickupWindowStart' => $cart->getPickupWindowStart()?->format(\DateTimeInterface::ATOM),
			'pickupWindowEnd' => $cart->getPickupWindowEnd()?->format(\DateTimeInterface::ATOM),
			'items' => $serializedItems,
		];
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
