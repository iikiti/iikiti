<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Controller\Api;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;
use iikiti\Extension\EcommerceWishlists\EcommerceWishlistsBundle;
use iikiti\Extension\EcommerceWishlists\Entity\BackInStockSubscription;
use iikiti\Extension\EcommerceWishlists\Entity\Wishlist;
use iikiti\Extension\EcommerceWishlists\Entity\WishlistItem;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceWishlistsBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1')]
final class StorefrontWishlistController extends AbstractController
{
	public const WISHLIST_COOKIE = 'iikiti_wishlist';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ConsentGateInterface $consentGate,
		private readonly InventoryAdjustmentService $inventoryService,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_back_in_stock_subscribe')]
		private readonly RateLimiterFactory $bisSubscribeLimiter,
		#[Autowire(service: 'limiter.ecommerce_wishlist_write')]
		private readonly RateLimiterFactory $wishlistWriteLimiter,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret,
	) {
	}

	#[Route('/wishlists/items', name: 'api_ecommerce_v1_wishlist_add_item', methods: ['POST'])]
	public function addItem(Request $request): JsonResponse
	{
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if (null === $site || $siteId <= 0) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		if (!$this->wishlistWriteLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['productId'] ?? null) || !is_int($data['variantId'] ?? null)) {
			return $this->json(['error' => 'productId and variantId are required.'], 422);
		}

		// Verify product and variant belong to the current site (prevent cross-tenant item injection).
		$variantBelongsToSite = (bool) $this->entityManager->getConnection()->fetchOne(
			'SELECT 1 FROM ecommerce_product_variants WHERE id = :variantId AND product_id = :productId AND site_id = :siteId',
			['variantId' => $data['variantId'], 'productId' => $data['productId'], 'siteId' => $siteId],
		);
		if (!$variantBelongsToSite) {
			return $this->json(['error' => 'Product or variant not found.'], 404);
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;
		$newGuestToken = null;

		if (null !== $userId) {
			/** @var Wishlist|null $wishlist */
			$wishlist = $this->entityManager->getRepository(Wishlist::class)->findOneBy(['siteId' => $siteId, 'userId' => $userId]);
			if (null === $wishlist) {
				$wishlist = new Wishlist($siteId, 'Wishlist', $userId, null);
				$this->entityManager->persist($wishlist);
				$this->entityManager->flush();
			}
		} else {
			$wishlist = null;
			$rawToken = $request->headers->get('X-Wishlist-Token') ?? $request->cookies->get(self::WISHLIST_COOKIE);
			// Only look up existing guest wishlist if token matches server-minted format (prevent fixation).
			if (is_string($rawToken) && 1 === preg_match('/^[a-f0-9]{48}$/D', $rawToken)) {
				$tokenHash = hash_hmac('sha256', 'wl:'.$rawToken, $this->appSecret);
				/** @var Wishlist|null $wishlist */
				$wishlist = $this->entityManager->getRepository(Wishlist::class)->findOneBy(['siteId' => $siteId, 'guestTokenHash' => $tokenHash]);
			}
			if (null === $wishlist) {
				$newGuestToken = bin2hex(random_bytes(24));
				$tokenHash = hash_hmac('sha256', 'wl:'.$newGuestToken, $this->appSecret);
				$wishlist = new Wishlist($siteId, 'Wishlist', null, $tokenHash);
				$this->entityManager->persist($wishlist);
				$this->entityManager->flush();
			}
		}

		$this->entityManager->getConnection()->executeStatement(
			'INSERT INTO ecommerce_wishlist_items (wishlist_id, product_id, variant_id, created_at) VALUES (:wishlistId, :productId, :variantId, :createdAt) ON CONFLICT DO NOTHING',
			[
				'wishlistId' => (int) $wishlist->getId(),
				'productId' => $data['productId'],
				'variantId' => $data['variantId'],
				'createdAt' => new \DateTimeImmutable()->format('Y-m-d H:i:s'),
			],
		);

		$payload = ['wishlistId' => $wishlist->getId(), 'variantId' => $data['variantId']];
		if (null !== $newGuestToken) {
			$payload['wishlistToken'] = $newGuestToken;
		}
		$response = $this->json($payload, 201);
		$response->headers->set('Cache-Control', 'private, no-store');

		// Only set guest wishlist cookie when functional consent is granted.
		if (null !== $newGuestToken && $this->consentGate->isCategoryAllowed($request, $site, ConsentCategory::FUNCTIONAL)) {
			$response->headers->setCookie(
				Cookie::create(self::WISHLIST_COOKIE)
					->withValue($newGuestToken)
					->withExpires(new \DateTimeImmutable('+30 days'))
					->withHttpOnly(true)
					->withSameSite(Cookie::SAMESITE_LAX)
					->withSecure($request->isSecure())
			);
		}

		return $response;
	}

	#[Route('/back-in-stock/subscribe', name: 'api_ecommerce_v1_bis_subscribe', methods: ['POST'])]
	public function subscribeBackInStock(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->bisSubscribeLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$email = is_array($data) && is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
		if (!is_array($data) || !is_int($data['variantId'] ?? null) || '' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $this->json(['error' => 'variantId and valid email are required.'], 422);
		}
		if (true !== ($data['consent'] ?? false)) {
			return $this->json(['error' => 'Explicit notification consent is required.'], 422);
		}
		$variantExists = (bool) $this->entityManager->getConnection()->fetchOne(
			'SELECT 1 FROM ecommerce_product_variants WHERE id = :variantId AND site_id = :siteId',
			['variantId' => $data['variantId'], 'siteId' => $siteId],
		);
		if (!$variantExists) {
			return $this->json(['error' => 'Variant not found.'], 404);
		}
		if ($this->inventoryService->getSiteAvailable($siteId, $data['variantId']) > 0) {
			return $this->json(['error' => 'Variant is currently in stock.'], 409);
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;
		$emailHash = hash_hmac('sha256', sprintf('bis:%d:%s', $siteId, $email), $this->appSecret);
		$rawUnsubToken = bin2hex(random_bytes(24));

		$sub = new BackInStockSubscription(
			siteId: $siteId,
			variantId: $data['variantId'],
			customerEmail: $email,
			emailHash: $emailHash,
			unsubscribeTokenHash: hash_hmac('sha256', 'bis_unsub:'.$rawUnsubToken, $this->appSecret),
			consentGranted: true,
			userId: $userId,
		);
		$this->entityManager->persist($sub);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['status' => 'already_subscribed'], 200);
		}

		$this->auditRecorder->record(
			summary: sprintf('Subscribed to back-in-stock alert for variant #%d', $data['variantId']),
			action: 'ecom_bis_subscribed',
			objectType: 'ecommerce_back_in_stock_subscriptions',
			objectId: $sub->getId(),
			siteId: $siteId,
		);

		return $this->json(['status' => 'subscribed', 'id' => $sub->getId()], 201);
	}

	#[Route('/back-in-stock/unsubscribe/{token}', name: 'api_ecommerce_v1_bis_unsubscribe_confirm', methods: ['GET'])]
	public function unsubscribeConfirm(string $token): Response
	{
		$safeToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$html = sprintf(
			'<!doctype html><html><body><form method="post" action="/api/ecommerce/v1/back-in-stock/unsubscribe/%s"><p>Confirm unsubscribing from back-in-stock alerts?</p><button type="submit">Unsubscribe</button></form></body></html>',
			rawurlencode($safeToken),
		);

		return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
	}

	#[Route('/back-in-stock/unsubscribe/{token}', name: 'api_ecommerce_v1_bis_unsubscribe', methods: ['POST'])]
	public function unsubscribe(string $token): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$tokenHash = hash_hmac('sha256', 'bis_unsub:'.$token, $this->appSecret);
		/** @var BackInStockSubscription|null $sub */
		$sub = $this->entityManager->getRepository(BackInStockSubscription::class)->findOneBy([
			'siteId' => $siteId,
			'unsubscribeTokenHash' => $tokenHash,
		]);
		if (null === $sub) {
			return $this->json(['error' => 'Invalid unsubscribe token.'], 404);
		}

		$sub->markUnsubscribed();
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Unsubscribed back-in-stock alert #%d', (int) $sub->getId()),
			action: 'ecom_bis_unsubscribed',
			objectType: 'ecommerce_back_in_stock_subscriptions',
			objectId: $sub->getId(),
			siteId: $sub->getSiteId(),
		);

		return $this->json(['status' => 'unsubscribed']);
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
