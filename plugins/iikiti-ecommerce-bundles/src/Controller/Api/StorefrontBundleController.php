<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\BundleSlot;
use iikiti\Extension\EcommerceBundles\Entity\CartBundleSelection;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceBundles\Service\BundleInventoryService;
use iikiti\Extension\EcommerceBundles\Service\BundlePriceResolver;
use iikiti\Extension\EcommerceBundles\Service\BundleService;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceBundlesBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/bundles')]
final class StorefrontBundleController extends AbstractController
{
	private const CART_COOKIE_NAME = 'iikiti_cart';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BundleService $bundleService,
		private readonly BundleInventoryService $bundleInventoryService,
		private readonly BundlePriceResolver $bundlePriceResolver,
		private readonly InventoryAdjustmentService $adjustmentService,
		private readonly CartService $cartService,
		#[Autowire(service: 'limiter.ecommerce_bundle_cart_write')]
		private readonly RateLimiterFactory $cartWriteLimiter,
	) {
	}

	#[Route('/{id<\d+>}', name: 'api_ecommerce_v1_bundles_get', methods: ['GET'])]
	public function getBundle(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$bundle = $this->entityManager->find(ProductBundle::class, $id);
		if (!$bundle instanceof ProductBundle || $bundle->getSiteId() !== $siteId || !$bundle->isEnabled()) {
			return $this->json(['error' => 'Bundle not found.'], 404);
		}

		$bundleVariant = $this->entityManager->find(ProductVariant::class, $bundle->getVariantId());
		if (!$bundleVariant instanceof ProductVariant || $bundleVariant->getSiteId() !== $siteId || !$bundleVariant->isEnabled()) {
			return $this->json(['error' => 'Bundle variant unavailable.'], 404);
		}

		$hydrated = $this->bundleService->loadHydrated($bundle);
		$compVariantIds = array_values(array_unique(array_map(
			static fn (BundleComponent $c): int => $c->getComponentVariantId(),
			$hydrated['components'],
		)));
		/** @var list<ProductVariant> $compVariants */
		$compVariants = [] !== $compVariantIds ?
			$this->entityManager->getRepository(ProductVariant::class)->findBy(['siteId' => $siteId, 'id' => $compVariantIds]) :
			[];
		$byId = [];
		foreach ($compVariants as $v) {
			if (null !== $v->getId()) {
				$byId[$v->getId()] = $v;
			}
		}

		$componentsOut = [];
		foreach ($hydrated['components'] as $c) {
			$cv = $byId[$c->getComponentVariantId()] ?? null;
			if (null === $cv) {
				continue;
			}
			$avail = (!$cv->isTrackInventory() || $cv->isAllowBackorder()) ?
				999999 :
				$this->adjustmentService->getSiteAvailable($siteId, $c->getComponentVariantId());
			$componentsOut[] = [
				'id' => $c->getId(),
				'slotId' => $c->getSlotId(),
				'componentVariantId' => $c->getComponentVariantId(),
				'sku' => $cv->getSku(),
				'title' => $cv->getTitle(),
				'quantity' => $c->getQuantity(),
				'defaultSelected' => $c->isDefaultSelected(),
				'unitPriceMinor' => $c->getPriceOverrideMinor() ?? $cv->getPrice()->amountMinor,
				'available' => $avail,
			];
		}

		$currencyCode = $bundleVariant->getPrice()->currencyCode;
		if (ProductBundle::TYPE_MIX_AND_MATCH === $bundle->getBundleType()) {
			$unitPriceMinor = $this->computeInitialMixAndMatchPrice($hydrated['slots'], $componentsOut);
		} else {
			$resolvedPrice = $this->bundlePriceResolver->resolveUnitPrice($siteId, $bundle->getVariantId(), 1, $currencyCode);
			$unitPriceMinor = null !== $resolvedPrice ? $resolvedPrice->amountMinor : $bundleVariant->getPrice()->amountMinor;
		}
		$availableQty = $this->bundleInventoryService->getAvailableBundleQuantity($siteId, $bundle);

		$bundleData = $bundle->toArray();
		$bundleData['currencyCode'] = $currencyCode;
		$bundleData['unitPriceMinor'] = $unitPriceMinor;
		$bundleData['availableQuantity'] = $availableQty;
		$bundleData['pricingMode'] = $bundle->getPricingMode();
		$bundleData['discountBps'] = $bundle->getDiscountBps();
		$bundleData['discountMinor'] = $bundle->getDiscountMinor();

		return $this->json([
			'bundle' => $bundleData,
			'slots' => array_map(static fn (BundleSlot $s): array => $s->toArray(), $hydrated['slots']),
			'components' => $componentsOut,
		]);
	}

	#[Route('/{id<\d+>}/add-to-cart', name: 'api_ecommerce_v1_bundles_add_to_cart', methods: ['POST'])]
	public function addToCart(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->cartWriteLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$bundle = $this->entityManager->find(ProductBundle::class, $id);
		if (!$bundle instanceof ProductBundle || $bundle->getSiteId() !== $siteId || !$bundle->isEnabled()) {
			return $this->json(['error' => 'Bundle not found.'], 404);
		}

		$bundleVariant = $this->entityManager->find(ProductVariant::class, $bundle->getVariantId());
		if (!$bundleVariant instanceof ProductVariant || $bundleVariant->getSiteId() !== $siteId || !$bundleVariant->isEnabled()) {
			return $this->json(['error' => 'Bundle variant unavailable.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$quantity = (int) ($data['quantity'] ?? 1);
		if ($quantity < 1 || $quantity > CartService::MAX_ITEM_QUANTITY) {
			return $this->json(['error' => 'Quantity must be between 1 and '.CartService::MAX_ITEM_QUANTITY.'.'], 422);
		}
		$hydrated = $this->bundleService->loadHydrated($bundle);
		$currencyCode = $bundleVariant->getPrice()->currencyCode;

		$selectedNormalized = [];
		$unitPriceMinor = $bundleVariant->getPrice()->amountMinor;
		$unitDiscountMinor = 0;

		if (ProductBundle::TYPE_MIX_AND_MATCH === $bundle->getBundleType()) {
			$rawSelected = is_array($data['selectedComponents'] ?? null) ? $data['selectedComponents'] : [];
			$validation = $this->validateAndPriceMixAndMatch($siteId, $bundle, $hydrated['slots'], $hydrated['components'], $rawSelected);
			if (isset($validation['error'])) {
				return $this->json(['error' => $validation['error']], 422);
			}
			$selectedNormalized = $validation['selected'];
			$unitPriceMinor = $validation['unitPriceMinor'];
			$unitDiscountMinor = $validation['unitDiscountMinor'];
		} else {
			$resolved = $this->bundlePriceResolver->resolveUnitPrice($siteId, $bundle->getVariantId(), $quantity, $currencyCode);
			if (null !== $resolved) {
				$unitPriceMinor = $resolved->amountMinor;
			}
		}

		$available = $this->bundleInventoryService->getAvailableBundleQuantity(
			$siteId,
			$bundle,
			[] !== $selectedNormalized ? $selectedNormalized : null,
		);
		if ($available < $quantity) {
			return $this->json(['error' => sprintf('Only %d bundle(s) currently available.', $available)], 409);
		}

		[$cart, $newGuestToken] = $this->getOrCreateCart($siteId, $request, $currencyCode);
		$cartItem = $this->cartService->addItem($cart, $bundle->getVariantId(), $quantity, $unitPriceMinor);

		if (ProductBundle::TYPE_MIX_AND_MATCH === $bundle->getBundleType()) {
			/** @var CartBundleSelection|null $existingSelection */
			$existingSelection = $this->entityManager->getRepository(CartBundleSelection::class)->findOneBy([
				'siteId' => $siteId,
				'cartId' => (int) $cart->getId(),
				'bundleVariantId' => $bundle->getVariantId(),
			]);
			if (null !== $existingSelection) {
				$existingSelection->
					setQuantity($cartItem->getQuantity())->
					setSelectedComponents($selectedNormalized)->
					setUnitDiscountMinor($unitDiscountMinor);
			} else {
				$selection = new CartBundleSelection(
					siteId: $siteId,
					cartId: (int) $cart->getId(),
					cartItemId: $cartItem->getId(),
					bundleId: (int) $bundle->getId(),
					bundleVariantId: $bundle->getVariantId(),
					quantity: $cartItem->getQuantity(),
					selectedComponents: $selectedNormalized,
					unitDiscountMinor: $unitDiscountMinor,
				);
				$this->entityManager->persist($selection);
			}
			$this->entityManager->flush();
		}

		$response = $this->json([
			'ok' => true,
			'cartId' => $cart->getId(),
			'cartItemId' => $cartItem->getId(),
			'quantity' => $cartItem->getQuantity(),
			'unitPriceMinor' => $unitPriceMinor,
			'unitDiscountMinor' => $unitDiscountMinor,
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		if (null !== $newGuestToken) {
			$response->headers->setCookie(
				Cookie::create(self::CART_COOKIE_NAME)->
					withValue($newGuestToken)->
					withHttpOnly(true)->
					withSameSite(Cookie::SAMESITE_LAX)->
					withSecure($request->isSecure())->
					withPath('/')->
					withExpires(time() + 86400 * 30),
			);
		}

		return $response;
	}

	/**
	 * @param list<BundleSlot>      $slots
	 * @param list<BundleComponent> $components
	 * @param array<mixed>          $rawSelected
	 *
	 * @return array{error: string}|array{selected: list<array{slotId: ?int, componentVariantId: int, quantityPerBundle: int}>, unitPriceMinor: int, unitDiscountMinor: int}
	 */
	private function validateAndPriceMixAndMatch(
		int $siteId,
		ProductBundle $bundle,
		array $slots,
		array $components,
		array $rawSelected,
	): array {
		$allowedBySlotAndVariant = [];
		$allowedByVariant = [];
		$compVariantIds = [];
		foreach ($components as $comp) {
			if (null !== $comp->getSlotId()) {
				$allowedBySlotAndVariant[sprintf('%d:%d', $comp->getSlotId(), $comp->getComponentVariantId())] = $comp;
			}
			$allowedByVariant[$comp->getComponentVariantId()] = $comp;
			$compVariantIds[] = $comp->getComponentVariantId();
		}

		$selected = [];
		$seenVariantIds = [];
		$countBySlot = [];
		$totalCount = 0;

		foreach ($rawSelected as $row) {
			if (!is_array($row)) {
				continue;
			}
			$vid = (int) ($row['componentVariantId'] ?? 0);
			if ($vid <= 0) {
				return ['error' => 'Invalid component variant ID.'];
			}
			if (isset($seenVariantIds[$vid])) {
				return ['error' => sprintf('Duplicate component variant #%d in selection.', $vid)];
			}
			$seenVariantIds[$vid] = true;

			$requestedSlotId = isset($row['slotId']) && is_numeric($row['slotId']) ? (int) $row['slotId'] : null;
			$comp = null !== $requestedSlotId ?
				($allowedBySlotAndVariant[sprintf('%d:%d', $requestedSlotId, $vid)] ?? null) :
				($allowedByVariant[$vid] ?? null);
			if (null === $comp) {
				return ['error' => sprintf('Variant #%d is not an allowed option for this bundle.', $vid)];
			}
			$qty = max(1, (int) ($row['quantityPerBundle'] ?? $comp->getQuantity()));
			$slotId = $comp->getSlotId();
			if (null !== $slotId) {
				$countBySlot[$slotId] = ($countBySlot[$slotId] ?? 0) + $qty;
			}
			$totalCount += $qty;
			$selected[] = [
				'slotId' => $slotId,
				'componentVariantId' => $vid,
				'quantityPerBundle' => $qty,
			];
		}

		foreach ($slots as $slot) {
			$sid = (int) $slot->getId();
			$picked = $countBySlot[$sid] ?? 0;
			if ($slot->isRequired() && $picked < $slot->getMinSelect()) {
				return ['error' => sprintf('Please select at least %d item(s) for "%s".', $slot->getMinSelect(), $slot->getTitle())];
			}
			if (!$slot->isRequired() && $picked > 0 && $picked < $slot->getMinSelect()) {
				return ['error' => sprintf('Please select at least %d item(s) for "%s".', $slot->getMinSelect(), $slot->getTitle())];
			}
			if ($picked > $slot->getMaxSelect()) {
				return ['error' => sprintf('Please select at most %d item(s) for "%s".', $slot->getMaxSelect(), $slot->getTitle())];
			}
		}

		if (null !== $bundle->getMinTotalItems() && $totalCount < $bundle->getMinTotalItems()) {
			return ['error' => sprintf('Please select at least %d total items.', $bundle->getMinTotalItems())];
		}
		if (null !== $bundle->getMaxTotalItems() && $totalCount > $bundle->getMaxTotalItems()) {
			return ['error' => sprintf('Please select at most %d total items.', $bundle->getMaxTotalItems())];
		}

		/** @var list<ProductVariant> $variants */
		$variants = [] !== $compVariantIds ?
			$this->entityManager->getRepository(ProductVariant::class)->findBy(['siteId' => $siteId, 'id' => array_values(array_unique($compVariantIds))]) :
			[];
		$priceMap = [];
		foreach ($variants as $v) {
			if (null !== $v->getId()) {
				$priceMap[$v->getId()] = $v->getPrice()->amountMinor;
			}
		}

		$componentSum = 0;
		foreach ($selected as $sc) {
			$comp = null !== $sc['slotId'] ?
				($allowedBySlotAndVariant[sprintf('%d:%d', $sc['slotId'], $sc['componentVariantId'])] ?? $allowedByVariant[$sc['componentVariantId']]) :
				$allowedByVariant[$sc['componentVariantId']];
			$unitMinor = $comp->getPriceOverrideMinor() ?? ($priceMap[$sc['componentVariantId']] ?? 0);
			$componentSum += max(0, $unitMinor) * $sc['quantityPerBundle'];
		}

		$unitDiscountMinor = match ($bundle->getPricingMode()) {
			ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF => (int) round(($componentSum * $bundle->getDiscountBps()) / 10000),
			ProductBundle::PRICING_COMPONENT_SUM_FIXED_OFF => min($componentSum, $bundle->getDiscountMinor()),
			default => 0,
		};

		return [
			'selected' => $selected,
			'unitPriceMinor' => max(0, $componentSum),
			'unitDiscountMinor' => max(0, $unitDiscountMinor),
		];
	}

	/**
	 * @param list<BundleSlot>                                                                                     $slots
	 * @param list<array{slotId: ?int, quantity: int, defaultSelected: bool, unitPriceMinor: int, available: int}> $componentsOut
	 */
	private function computeInitialMixAndMatchPrice(array $slots, array $componentsOut): int
	{
		$sum = 0;
		$hasDefault = false;
		foreach ($componentsOut as $comp) {
			if ($comp['defaultSelected'] && $comp['available'] > 0) {
				$sum += max(0, $comp['unitPriceMinor']) * max(1, $comp['quantity']);
				$hasDefault = true;
			}
		}
		if ($hasDefault) {
			return $sum;
		}

		// Fallback to cheapest in-stock options meeting each required slot's minSelect.
		foreach ($slots as $slot) {
			if (!$slot->isRequired() || $slot->getMinSelect() <= 0) {
				continue;
			}
			$sid = $slot->getId();
			$candidates = array_values(array_filter(
				$componentsOut,
				static fn (array $c): bool => $c['slotId'] === $sid && $c['available'] > 0,
			));
			usort($candidates, static fn (array $a, array $b): int => $a['unitPriceMinor'] <=> $b['unitPriceMinor']);
			$need = $slot->getMinSelect();
			foreach ($candidates as $cand) {
				if ($need <= 0) {
					break;
				}
				$sum += max(0, $cand['unitPriceMinor']) * max(1, $cand['quantity']);
				--$need;
			}
		}

		return $sum;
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

	/**
	 * @return array{0: Cart, 1: ?string}
	 */
	private function getOrCreateCart(int $siteId, Request $request, string $currencyCode): array
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			return [$this->cartService->getOrCreateUserCart($siteId, (int) $user->getId(), $currencyCode), null];
		}

		$rawToken = $request->cookies->get(self::CART_COOKIE_NAME);
		if (is_string($rawToken) && '' !== trim($rawToken)) {
			return [$this->cartService->getOrCreateGuestCart($siteId, trim($rawToken), $currencyCode), null];
		}

		$newToken = bin2hex(random_bytes(32));

		return [$this->cartService->getOrCreateGuestCart($siteId, $newToken, $currencyCode), $newToken];
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('No active site.');
		}
		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId || $siteId <= 0) {
			throw $this->createNotFoundException('No active site.');
		}

		return (int) $siteId;
	}
}
