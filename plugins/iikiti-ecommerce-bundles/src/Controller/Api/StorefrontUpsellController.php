<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Controller\Api;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;
use iikiti\Extension\EcommerceBundles\Entity\MerchandisingRule;
use iikiti\Extension\EcommerceBundles\Entity\UpsellOfferToken;
use iikiti\Extension\EcommerceBundles\Service\MerchandisingRuleEvaluator;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCheckout\Service\GuestOrderAccessGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceBundlesBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/upsells')]
final class StorefrontUpsellController extends AbstractController
{
	private const CART_COOKIE_NAME = 'iikiti_cart';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly MerchandisingRuleEvaluator $ruleEvaluator,
		private readonly CartService $cartService,
		private readonly GuestOrderAccessGuard $guestOrderAccessGuard,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_upsell_accept')]
		private readonly RateLimiterFactory $upsellAcceptLimiter,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		#[Autowire(service: 'limiter.ecommerce_upsell_recommend')]
		private readonly ?RateLimiterFactory $recommendLimiter = null,
	) {
	}

	#[Route('/recommendations', name: 'api_ecommerce_v1_upsells_recommendations', methods: ['GET'])]
	public function recommendations(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (null !== $this->recommendLimiter && !$this->recommendLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}
		$placement = $request->query->getString('placement', MerchandisingRule::PLACEMENT_CART);
		if (!in_array($placement, [
			MerchandisingRule::PLACEMENT_CART,
			MerchandisingRule::PLACEMENT_CHECKOUT,
			MerchandisingRule::PLACEMENT_POST_PURCHASE,
		], true)) {
			return $this->json(['error' => 'Invalid placement.'], 422);
		}

		$contextVariantIds = [];
		$contextProductIds = [];
		$subtotalMinor = 0;
		$cartId = null;
		$sourceOrderId = null;

		if (MerchandisingRule::PLACEMENT_POST_PURCHASE === $placement) {
			$orderNumber = trim($request->query->getString('orderNumber', ''));
			if ('' === $orderNumber) {
				return $this->json(['recommendations' => []]);
			}
			/** @var Order|null $order */
			$order = $this->entityManager->getRepository(Order::class)->findOneBy([
				'siteId' => $siteId,
				'orderNumber' => $orderNumber,
			]);
			$user = $this->getUser();
			$userId = $user instanceof User ? (int) $user->getId() : null;
			$guestToken = $request->headers->get('X-Guest-Order-Token');
			if (null === $guestToken || '' === trim($guestToken)) {
				$queryToken = $request->query->get('guestOrderToken');
				$guestToken = is_string($queryToken) ? $queryToken : null;
			}
			if (null === $order || !$this->guestOrderAccessGuard->canAccess($order, $siteId, $userId, $guestToken)) {
				return $this->json(['error' => 'Order not found or unauthorized.'], 403);
			}
			$sourceOrderId = (int) $order->getId();
			$subtotalMinor = $order->getTotal()->amountMinor;

			$conn = $this->entityManager->getConnection();
			$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
			$rows = $conn->fetchAllAssociative(
				sprintf(
					'SELECT oi.variant_id, pv.product_id
					 FROM %1$s.ecommerce_order_items oi
					 LEFT JOIN %1$s.ecommerce_product_variants pv ON pv.id = oi.variant_id AND pv.site_id = :siteId
					 WHERE oi.order_id = :orderId',
					$qSchema,
				),
				['orderId' => $sourceOrderId, 'siteId' => $siteId],
			);
			foreach ($rows as $row) {
				$contextVariantIds[] = (int) $row['variant_id'];
				if (isset($row['product_id'])) {
					$contextProductIds[] = (int) $row['product_id'];
				}
			}
		} else {
			$cart = $this->findCurrentCart($siteId, $request);
			if (null !== $cart && null !== $cart->getId()) {
				$cartId = $cart->getId();
				$items = $this->cartService->getItems($cart);
				$vids = [];
				foreach ($items as $item) {
					$vids[] = $item->getVariantId();
					$subtotalMinor += $item->getUnitPriceMinor() * $item->getQuantity();
				}
				$contextVariantIds = array_values(array_unique($vids));
				if ([] !== $contextVariantIds) {
					/** @var list<ProductVariant> $variants */
					$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
						'siteId' => $siteId,
						'id' => $contextVariantIds,
					]);
					foreach ($variants as $v) {
						$contextProductIds[] = $v->getProductId();
					}
					$contextProductIds = array_values(array_unique($contextProductIds));
				}
			}
		}

		$recs = $this->ruleEvaluator->evaluate(
			siteId: $siteId,
			placement: $placement,
			contextVariantIds: $contextVariantIds,
			contextProductIds: $contextProductIds,
			subtotalMinor: $subtotalMinor,
			cartId: $cartId,
			sourceOrderId: $sourceOrderId,
			mintTokens: true,
		);

		$response = $this->json(['recommendations' => $recs]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/accept', name: 'api_ecommerce_v1_upsells_accept', methods: ['POST'])]
	public function accept(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->upsellAcceptLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$rawToken = is_array($data) ? (string) ($data['offerToken'] ?? '') : '';
		$token = $this->ruleEvaluator->findValidOfferToken($siteId, $rawToken);
		if (null === $token || null === $token->getId() || MerchandisingRule::PLACEMENT_POST_PURCHASE === $token->getPlacement()) {
			return $this->json(['error' => 'Offer token is invalid or expired.'], 422);
		}

		$tokenId = $token->getId();
		$variant = $this->entityManager->find(ProductVariant::class, $token->getTargetVariantId());
		if (!$variant instanceof ProductVariant || $variant->getSiteId() !== $siteId || !$variant->isEnabled()) {
			return $this->json(['error' => 'Offered variant is no longer available.'], 404);
		}

		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $request, $tokenId, $variant): array {
			/** @var UpsellOfferToken|null $lockedToken */
			$lockedToken = $this->entityManager->find(UpsellOfferToken::class, $tokenId, LockMode::PESSIMISTIC_WRITE);
			if (null === $lockedToken || $lockedToken->getSiteId() !== $siteId || $lockedToken->isExpired() || null !== $lockedToken->getAcceptedAt() || null !== $lockedToken->getCartId()) {
				return ['status' => 422, 'error' => 'Offer token is invalid, already used, or expired.'];
			}

			[$cart, $newGuestToken] = $this->getOrCreateCart($siteId, $request, $variant->getPrice()->currencyCode);
			$cartItem = $this->cartService->addItem($cart, $lockedToken->getTargetVariantId(), 1, $variant->getPrice()->amountMinor);

			$lockedToken->setCartId((int) $cart->getId());
			$lockedToken->markAccepted();
			$this->entityManager->flush();

			return [
				'status' => 200,
				'cartId' => (int) $cart->getId(),
				'cartItemId' => $cartItem->getId(),
				'ruleId' => $lockedToken->getRuleId(),
				'placement' => $lockedToken->getPlacement(),
				'targetVariantId' => $lockedToken->getTargetVariantId(),
				'tokenId' => (int) $lockedToken->getId(),
				'newGuestToken' => $newGuestToken,
			];
		});

		if (200 !== $result['status']) {
			return $this->json(['error' => $result['error']], $result['status']);
		}

		$this->auditRecorder->record(
			summary: sprintf('Accepted %s upsell offer (rule #%d, variant #%d)', $result['placement'], $result['ruleId'], $result['targetVariantId']),
			action: 'ecom_upsell_accepted',
			objectType: 'ecommerce_upsell_offers',
			objectId: $result['tokenId'],
			details: [
				'rule_id' => $result['ruleId'],
				'placement' => $result['placement'],
				'target_variant_id' => $result['targetVariantId'],
				'mode' => 'cart_add',
			],
			siteId: $siteId,
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: 'ecommerce.upsell.accepted',
			triggerPayload: [
				'site_id' => $siteId,
				'rule_id' => $result['ruleId'],
				'placement' => $result['placement'],
				'target_variant_id' => $result['targetVariantId'],
				'mode' => 'cart_add',
			],
		);

		$response = $this->json([
			'ok' => true,
			'mode' => 'cart_add',
			'cartId' => $result['cartId'],
			'cartItemId' => $result['cartItemId'],
		]);
		$response->headers->set('Cache-Control', 'private, no-store');
		$newGuestToken = $result['newGuestToken'] ?? null;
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

	#[Route('/post-purchase/accept', name: 'api_ecommerce_v1_upsells_post_purchase_accept', methods: ['POST'])]
	public function acceptPostPurchase(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->upsellAcceptLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$rawToken = (string) ($data['offerToken'] ?? '');
		$orderNumber = trim((string) ($data['orderNumber'] ?? ''));
		$guestToken = $request->headers->get('X-Guest-Order-Token');
		if (null === $guestToken || '' === trim($guestToken)) {
			$guestToken = isset($data['guestOrderToken']) && is_string($data['guestOrderToken']) ? $data['guestOrderToken'] : null;
		}

		$token = $this->ruleEvaluator->findValidOfferToken($siteId, $rawToken);
		if (null === $token || null === $token->getId() || MerchandisingRule::PLACEMENT_POST_PURCHASE !== $token->getPlacement()) {
			return $this->json(['error' => 'Offer token is invalid or expired.'], 422);
		}
		if (null === $token->getSourceOrderId()) {
			return $this->json(['error' => 'Offer token is missing source order binding.'], 422);
		}

		$tokenId = $token->getId();

		/** @var Order|null $order */
		$order = '' !== $orderNumber ?
			$this->entityManager->getRepository(Order::class)->findOneBy(['siteId' => $siteId, 'orderNumber' => $orderNumber]) :
			null;
		$user = $this->getUser();
		$userId = $user instanceof User ? (int) $user->getId() : null;
		if (null === $order || !$this->guestOrderAccessGuard->canAccess($order, $siteId, $userId, $guestToken)) {
			return $this->json(['error' => 'Source order not found or unauthorized.'], 403);
		}
		$orderId = (int) $order->getId();
		if ($token->getSourceOrderId() !== $orderId) {
			return $this->json(['error' => 'Offer token does not match the specified order.'], 403);
		}

		$variant = $this->entityManager->find(ProductVariant::class, $token->getTargetVariantId());
		if (!$variant instanceof ProductVariant || $variant->getSiteId() !== $siteId || !$variant->isEnabled()) {
			return $this->json(['error' => 'Offered variant is no longer available.'], 404);
		}

		// Standard confirmation flow: reuse authenticated user cart or create a guest
		// express add-on cart requiring normal checkout confirmation.
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $orderId, $tokenId, $variant): array {
			/** @var UpsellOfferToken|null $lockedToken */
			$lockedToken = $this->entityManager->find(UpsellOfferToken::class, $tokenId, LockMode::PESSIMISTIC_WRITE);
			if (null === $lockedToken || $lockedToken->getSiteId() !== $siteId || $lockedToken->isExpired() || null !== $lockedToken->getAcceptedAt()) {
				return ['status' => 422, 'error' => 'Offer token is invalid, already accepted, or expired.'];
			}
			if (null === $lockedToken->getSourceOrderId() || $lockedToken->getSourceOrderId() !== $orderId) {
				return ['status' => 403, 'error' => 'Offer token does not match the specified order.'];
			}

			$currencyCode = $variant->getPrice()->currencyCode;
			$newGuestCartToken = null;
			if (null !== $userId && $userId > 0) {
				$cart = $this->cartService->getOrCreateUserCart($siteId, $userId, $currencyCode);
			} else {
				$newGuestCartToken = bin2hex(random_bytes(32));
				$cart = new Cart($siteId, $currencyCode, null, hash('sha256', $newGuestCartToken));
				$this->entityManager->persist($cart);
				$this->entityManager->flush();
			}

			$this->cartService->addItem($cart, $lockedToken->getTargetVariantId(), 1, $variant->getPrice()->amountMinor);
			$lockedToken->setCartId((int) $cart->getId());
			$lockedToken->markAccepted();
			$this->entityManager->flush();

			return [
				'status' => 200,
				'cartId' => (int) $cart->getId(),
				'ruleId' => $lockedToken->getRuleId(),
				'targetVariantId' => $lockedToken->getTargetVariantId(),
				'tokenId' => (int) $lockedToken->getId(),
				'newGuestCartToken' => $newGuestCartToken,
			];
		});

		if (200 !== $result['status']) {
			return $this->json(['error' => $result['error']], $result['status']);
		}

		$this->auditRecorder->record(
			summary: sprintf('Accepted post-purchase upsell offer from order #%d (rule #%d, variant #%d)', $orderId, $result['ruleId'], $result['targetVariantId']),
			action: 'ecom_upsell_accepted',
			objectType: 'ecommerce_upsell_offers',
			objectId: $result['tokenId'],
			details: [
				'rule_id' => $result['ruleId'],
				'placement' => MerchandisingRule::PLACEMENT_POST_PURCHASE,
				'source_order_id' => $orderId,
				'target_variant_id' => $result['targetVariantId'],
				'mode' => 'express_cart',
			],
			siteId: $siteId,
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: 'ecommerce.upsell.accepted',
			triggerPayload: [
				'site_id' => $siteId,
				'rule_id' => $result['ruleId'],
				'placement' => MerchandisingRule::PLACEMENT_POST_PURCHASE,
				'target_variant_id' => $result['targetVariantId'],
				'mode' => 'express_cart',
			],
		);

		$response = $this->json([
			'ok' => true,
			'mode' => 'express_cart',
			'cartId' => $result['cartId'],
			'checkoutUrl' => '/checkout?cartId='.$result['cartId'],
		]);
		$response->headers->set('Cache-Control', 'private, no-store');
		$newGuestCartToken = $result['newGuestCartToken'] ?? null;
		if (null !== $newGuestCartToken) {
			$response->headers->setCookie(
				Cookie::create(self::CART_COOKIE_NAME)->
					withValue($newGuestCartToken)->
					withHttpOnly(true)->
					withSameSite(Cookie::SAMESITE_LAX)->
					withSecure($request->isSecure())->
					withPath('/')->
					withExpires(time() + 86400 * 30),
			);
		}

		return $response;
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

	private function findCurrentCart(int $siteId, Request $request): ?Cart
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			/** @var Cart|null $cart */
			$cart = $this->entityManager->getRepository(Cart::class)->findOneBy([
				'siteId' => $siteId,
				'userId' => (int) $user->getId(),
			]);

			return $cart;
		}

		$rawToken = $request->cookies->get(self::CART_COOKIE_NAME);
		if (!is_string($rawToken) || '' === trim($rawToken)) {
			return null;
		}

		/** @var Cart|null $cart */
		$cart = $this->entityManager->getRepository(Cart::class)->findOneBy([
			'siteId' => $siteId,
			'guestTokenHash' => hash('sha256', trim($rawToken)),
		]);

		return $cart;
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
