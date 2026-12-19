<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Service\GuestOrderAccessGuard;
use iikiti\Extension\EcommerceCheckout\Service\OrderModificationPolicy;
use iikiti\Extension\EcommerceCheckout\Service\OrderModificationService;
use iikiti\Extension\EcommerceCore\Contract\OrderModificationGuardInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/orders')]
final class OrderModificationController extends AbstractController
{
	/** @var list<OrderModificationGuardInterface> */
	private array $modificationGuards = [];

	/**
	 * @param iterable<OrderModificationGuardInterface> $modificationGuards
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly GuestOrderAccessGuard $guestGuard,
		private readonly OrderModificationPolicy $policy,
		private readonly OrderModificationService $modificationService,
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_order_modify')]
		private readonly RateLimiterFactory $orderModifyLimiter,
		#[AutowireIterator('iikiti.ecommerce.order_modification_guard')]
		iterable $modificationGuards = [],
	) {
		foreach ($modificationGuards as $guard) {
			$this->modificationGuards[] = $guard;
		}
	}

	#[Route('/{orderNumber}/cancel', name: 'api_ecommerce_v1_order_cancel', methods: ['POST'])]
	public function cancel(string $orderNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin order mutation rejected.'], 403);
		}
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

	#[Route('/{orderNumber}/payment', name: 'api_ecommerce_v1_order_payment_retry', methods: ['POST'])]
	public function retryPayment(string $orderNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin order mutation rejected.'], 403);
		}
		if (!$this->orderModifyLimiter->create(($request->getClientIp() ?? 'unknown').':'.trim($orderNumber))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		/** @var Order|null $order */
		$order = $this->entityManager->getRepository(Order::class)->findOneBy([
			'siteId' => $siteId,
			'orderNumber' => trim($orderNumber),
		]);
		if (null === $order || !$this->authorizeOrderAccess($order, $request)) {
			return $this->json(['error' => 'Order not found.'], 404);
		}

		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);
		$hasShipped = $this->hasPackedOrShippedShipment($siteId, (int) $order->getId());
		if (!$this->policy->canModify($order, $settings, OrderModificationPolicy::ACTION_PAYMENT, $hasShipped, false, false)) {
			return $this->json(['error' => 'Payment method cannot be changed for this order.'], 409);
		}

		$response = $this->json(['orderNumber' => $order->getOrderNumber(), 'state' => $order->getState(), 'status' => 'payment_retry_ready']);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/{orderNumber}/address', name: 'api_ecommerce_v1_order_address_change', methods: ['PATCH'])]
	public function changeAddress(string $orderNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin order mutation rejected.'], 403);
		}
		if (!$this->orderModifyLimiter->create(($request->getClientIp() ?? 'unknown').':'.trim($orderNumber))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		/** @var Order|null $order */
		$order = $this->entityManager->getRepository(Order::class)->findOneBy([
			'siteId' => $siteId,
			'orderNumber' => trim($orderNumber),
		]);
		if (null === $order || !$this->authorizeOrderAccess($order, $request)) {
			return $this->json(['error' => 'Order not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['country'] ?? null) || '' === trim($data['country'])) {
			return $this->json(['error' => 'A valid destination country is required.'], 422);
		}

		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);
		$orderId = (int) $order->getId();
		try {
			$this->entityManager->wrapInTransaction(function () use ($siteId, $orderId, $settings): void {
				/** @var Order|null $locked */
				$locked = $this->entityManager->find(Order::class, $orderId, LockMode::PESSIMISTIC_WRITE);
				if (null === $locked) {
					throw new \DomainException('Order not found.');
				}
				$hasShipped = $this->hasPackedOrShippedShipment($siteId, $orderId);
				if (!$this->policy->canModify($locked, $settings, OrderModificationPolicy::ACTION_ADDRESS, $hasShipped, false, false)) {
					throw new \DomainException('Shipping address cannot be modified for this order.');
				}
				foreach ($this->modificationGuards as $guard) {
					$denial = $guard->canModify($siteId, $orderId, OrderModificationPolicy::ACTION_ADDRESS);
					if (null !== $denial) {
						throw new \DomainException(sprintf('Order address cannot be modified (%s).', $denial));
					}
				}
				// Never trust client-supplied totals: fail closed on already-paid orders requiring repricing.
				if (Order::STATE_PAID === $locked->getState()) {
					throw new \DomainException('Address change requires repricing on an already-paid order.');
				}
			});
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		$this->auditRecorder->record(
			summary: sprintf('Updated shipping address for order %s', $order->getOrderNumber()),
			action: 'ecom_order_modified',
			objectType: 'ecommerce_orders',
			objectId: $order->getId(),
			siteId: $siteId,
		);

		$response = $this->json(['orderNumber' => $order->getOrderNumber(), 'state' => $order->getState(), 'status' => 'address_updated']);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function hasPackedOrShippedShipment(int $siteId, int $orderId): bool
	{
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		return (int) $conn->fetchOne(
			sprintf("SELECT COUNT(*) FROM %s.ecommerce_shipments WHERE site_id = :siteId AND order_id = :orderId AND state IN ('packed', 'shipped', 'in_transit', 'delivered')", $qSchema),
			['siteId' => $siteId, 'orderId' => $orderId],
		) > 0;
	}

	private function isSameOriginSafe(Request $request): bool
	{
		if (null !== $request->headers->get('X-Order-Token') || str_starts_with($request->headers->get('Authorization', ''), 'Bearer ')) {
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

		return true;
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
