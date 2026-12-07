<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Service\GuestOrderAccessGuard;
use iikiti\Extension\EcommerceCheckout\Service\OrderModificationService;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/orders')]
final class OrderModificationController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly GuestOrderAccessGuard $guestGuard,
		private readonly OrderModificationService $modificationService,
		private readonly StoreSettingsRepository $settingsRepository,
		#[Autowire(service: 'limiter.ecommerce_order_modify')]
		private readonly RateLimiterFactory $orderModifyLimiter,
	) {
	}

	#[Route('/{orderNumber}/cancel', name: 'api_ecommerce_v1_order_cancel', methods: ['POST'])]
	public function cancel(string $orderNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->orderModifyLimiter->create(($request->getClientIp() ?? 'unknown').':'.trim($orderNumber))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		/** @var Order|null $order */
		$order = $this->entityManager->getRepository(Order::class)->findOneBy([
			'siteId' => $siteId,
			'orderNumber' => trim($orderNumber),
		]);
		if (null === $order || !$this->authorizeOrderAccess($order, $request)) {
			// Uniform 404 prevents order-number enumeration.
			return $this->json(['error' => 'Order not found.'], 404);
		}

		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);
		try {
			$updated = $this->modificationService->selfCancel((int) $order->getId(), $settings);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json(['orderNumber' => $updated->getOrderNumber(), 'state' => $updated->getState()]);
	}

	private function authorizeOrderAccess(Order $order, Request $request): bool
	{
		$user = $this->getUser();
		$authenticatedUserId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		$token = $request->headers->get('X-Order-Token');
		if (null === $token) {
			$auth = $request->headers->get('Authorization', '');
			if (str_starts_with($auth, 'Bearer ')) {
				$token = substr($auth, 7);
			}
		}

		return $this->guestGuard->canAccess($order, $order->getSiteId(), $authenticatedUserId, is_string($token) ? $token : null);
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
