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
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Entity\CartItem;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Message\SendOrderEmailMessage;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCheckout\Service\GuestOrderAccessGuard;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/checkout')]
final class StorefrontCheckoutController extends AbstractController
{
	private const CART_COOKIE_NAME = 'iikiti_cart';

	/** @var list<PriceResolverInterface> */
	private array $priceResolvers = [];

	/**
	 * @param iterable<PriceResolverInterface> $priceResolvers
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
	) {
		foreach ($priceResolvers as $resolver) {
			$this->priceResolvers[] = $resolver;
		}
		usort($this->priceResolvers, static fn (PriceResolverInterface $a, PriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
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

		$rawGuestToken = null;
		try {
			/** @var Order $order */
			$order = $this->entityManager->wrapInTransaction(function () use ($siteId, $cartId, $email, $userId, $customerGroupIds, &$rawGuestToken): Order {
				$conn = $this->entityManager->getConnection();
				$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

				// Lock Cart & StoreSettings with PESSIMISTIC_WRITE to prevent duplicate orders & sequence races.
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
				if (null !== $settings->getId()) {
					$this->entityManager->lock($settings, LockMode::PESSIMISTIC_WRITE);
					$this->entityManager->refresh($settings);
				}
				$currency = $settings->getBaseCurrency();

				$subtotalMinor = 0;
				$orderLineSnapshots = [];
				foreach ($items as $item) {
					$variantRow = $conn->fetchAssociative(
						sprintf('SELECT sku, price_minor FROM %s.ecommerce_product_variants WHERE id = :id AND site_id = :siteId AND enabled = TRUE', $qSchema),
						['id' => $item->getVariantId(), 'siteId' => $siteId],
					);
					if (false === $variantRow) {
						throw new \DomainException('One or more cart items are no longer available.');
					}
					$unitPriceMinor = (int) ($variantRow['price_minor'] ?? 0);
					foreach ($this->priceResolvers as $resolver) {
						$resolved = $resolver->resolveUnitPrice($siteId, $item->getVariantId(), $item->getQuantity(), $currency, $customerGroupIds);
						if (null !== $resolved) {
							$unitPriceMinor = $resolved->amountMinor;
							break;
						}
					}
					$lineTotal = max(0, $unitPriceMinor) * $item->getQuantity();
					$subtotalMinor += $lineTotal;
					$sku = is_string($variantRow['sku'] ?? null) ? $variantRow['sku'] : 'SKU-'.$item->getVariantId();
					$orderLineSnapshots[] = [
						'variantId' => $item->getVariantId(),
						'sku' => $sku,
						'title' => $sku,
						'quantity' => $item->getQuantity(),
						'unitPriceMinor' => max(0, $unitPriceMinor),
						'totalMinor' => $lineTotal,
					];
				}

				$seq = $settings->getNextOrderSequence();
				$settings->setNextOrderSequence($seq + 1);
				$orderNumber = $settings->getOrderNumberPrefix().$seq;

				$createdOrder = new Order($siteId, $orderNumber, $email, Money::ofMinor($subtotalMinor, $currency), $userId);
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
				foreach ($orderLineSnapshots as $snap) {
					$conn->executeStatement(
						sprintf('INSERT INTO %s.ecommerce_order_items (order_id, variant_id, sku, title, quantity, unit_price_minor, total_minor) VALUES (:orderId, :variantId, :sku, :title, :quantity, :unitPriceMinor, :totalMinor)', $qSchema),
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
				}

				foreach ($items as $item) {
					$this->entityManager->remove($item);
				}
				$lockedCart->setAppliedCouponCode(null);
				$this->entityManager->flush();

				return $createdOrder;
			});
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		// Post-commit side effects: audit & email dispatch only after transaction commits.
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
		));

		$payload = [
			'orderNumber' => $order->getOrderNumber(),
			'state' => $order->getState(),
			'grandTotalMinor' => $order->getTotal()->amountMinor,
			'currencyCode' => $order->getTotal()->currencyCode,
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

		return true;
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
