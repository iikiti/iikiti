<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;
use iikiti\Extension\EcommerceAbandonedCart\Service\AbandonedCartService;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceAbandonedCartBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/abandoned-cart')]
final class StorefrontAbandonedCartController extends AbstractController
{
	public function __construct(
		private readonly AbandonedCartService $service,
		private readonly EntityManagerInterface $entityManager,
		#[Autowire(service: 'limiter.ecommerce_abandoned_cart_capture')]
		private readonly RateLimiterFactory $captureLimiter,
		#[Autowire(service: 'limiter.ecommerce_abandoned_cart_token')]
		private readonly RateLimiterFactory $tokenLimiter,
	) {
	}

	#[Route('/capture', name: 'api_ecommerce_v1_abandoned_cart_capture', methods: ['POST'])]
	public function capture(Request $request): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);

		if (!$this->captureLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Too many requests.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['email'] ?? null)) {
			return $this->json(['error' => 'email is required.'], 422);
		}

		// Resolve caller's own active cart server-side (never trust client-supplied cartId).
		$cart = $this->resolveCart($siteId, $request);
		if (null === $cart || null === $cart->getId()) {
			return $this->json(['error' => 'Active cart not found.'], 404);
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		try {
			$result = $this->service->captureConsent($request, $site, $cart->getId(), $data['email'], $userId);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 403);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$response = $this->json(['status' => 'captured', 'recoveryId' => $result['recoveryId']], 201);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/recover/{token}', name: 'api_ecommerce_v1_abandoned_cart_recover', methods: ['GET'])]
	public function recover(Request $request, string $token): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if (!$this->tokenLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Too many requests.'], 429);
		}

		$recovery = $this->service->findByRecoveryToken($token, $siteId);
		if (null === $recovery) {
			return $this->json(['error' => 'Recovery link is invalid or expired.'], 404);
		}

		$response = $this->json([
			'cartId' => $recovery->getCartId(),
			'couponCode' => $recovery->getGeneratedCouponCode(),
			'status' => $recovery->getStatus(),
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/unsubscribe/{token}', name: 'api_ecommerce_v1_abandoned_cart_unsubscribe_confirm', methods: ['GET'])]
	public function unsubscribeConfirm(string $token): Response
	{
		$safeToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$html = sprintf(
			'<!doctype html><html><body><form method="post" action="/api/ecommerce/v1/abandoned-cart/unsubscribe/%s"><p>Confirm unsubscribing from abandoned cart reminders?</p><button type="submit">Unsubscribe</button></form></body></html>',
			rawurlencode($safeToken),
		);

		return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
	}

	#[Route('/unsubscribe/{token}', name: 'api_ecommerce_v1_abandoned_cart_unsubscribe', methods: ['POST'])]
	public function unsubscribe(Request $request, string $token): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if (!$this->tokenLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Too many requests.'], 429);
		}

		if (!$this->service->unsubscribeByToken($token, $siteId)) {
			return $this->json(['error' => 'Invalid unsubscribe token.'], 404);
		}

		$response = $this->json(['status' => 'unsubscribed']);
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
		$guestToken = $request->headers->get('X-Cart-Token') ?? $request->cookies->get('iikiti_cart');
		if (is_string($guestToken) && '' !== trim($guestToken)) {
			/** @var Cart|null $guestCart */
			$guestCart = $this->entityManager->getRepository(Cart::class)->findOneBy([
				'siteId' => $siteId,
				'guestTokenHash' => hash('sha256', $guestToken),
			]);

			return $guestCart;
		}

		return null;
	}
}
