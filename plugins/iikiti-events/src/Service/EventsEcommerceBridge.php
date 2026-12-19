<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceCatalog\Entity\Product;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOrderLink;
use iikiti\Extension\Events\Entity\EventTicketTier;

/**
 * Optional/soft bridge to iikiti-ecommerce-catalog & iikiti-ecommerce-checkout.
 *
 * `EventOccurrenceTierStock` / `events_capacity_holds` remain the single source
 * of truth for capacity. Backing `ProductVariant` rows ALWAYS set
 * `trackInventory = false` to avoid split-brain stock or cross-plugin deadlocks.
 */
final readonly class EventsEcommerceBridge
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private ?CartService $cartService = null,
	) {
	}

	public function isCheckoutActive(int $siteId): bool
	{
		if (null === $this->cartService) {
			return false;
		}

		return $this->activationChecker->isActive('iikiti-ecommerce-checkout', (string) $siteId) &&
			$this->activationChecker->isActive('iikiti-ecommerce-catalog', (string) $siteId);
	}

	/**
	 * @return array{fullVariantId: int, depositVariantId: int|null, balanceVariantId: int|null}
	 */
	public function syncTierToCatalog(Event $event, EventTicketTier $tier): array
	{
		$siteId = $tier->getSiteId();
		if (!$this->isCheckoutActive($siteId)) {
			throw new \DomainException('E-commerce checkout and catalog plugins must be active on this site.');
		}

		$product = $this->findOrCreateBackingProduct(
			$siteId,
			sprintf('evt-tier-%d-%d', $event->getId() ?? 0, $tier->getId() ?? 0),
			sprintf('%s — %s', $event->getTitle(), $tier->getName()),
			$tier->getCurrencyCode(),
			$tier->getTaxClassCode(),
		);
		$productId = (int) $product->getId();

		$fullVariant = $this->upsertVariant(
			$siteId,
			$productId,
			sprintf('EVT-%d-T%d-FULL', $event->getId() ?? 0, $tier->getId() ?? 0),
			sprintf('%s (Full Price)', $tier->getName()),
			$tier->getPriceMinor(),
			$tier->getCurrencyCode(),
			$tier->getTaxClassCode(),
			true,
		);
		$tier->setEcommerceVariantId((int) $fullVariant->getId());

		$depositVariantId = null;
		$balanceVariantId = null;
		if (EventTicketTier::KIND_DEPOSIT === $tier->getTierKind() && null !== $tier->getDepositMinor() && $tier->getDepositMinor() > 0 && $tier->getDepositMinor() < $tier->getPriceMinor()) {
			$depositVariant = $this->upsertVariant(
				$siteId,
				$productId,
				sprintf('EVT-%d-T%d-DEP', $event->getId() ?? 0, $tier->getId() ?? 0),
				sprintf('%s (Deposit)', $tier->getName()),
				$tier->getDepositMinor(),
				$tier->getCurrencyCode(),
				$tier->getTaxClassCode(),
				false,
			);
			$depositVariantId = (int) $depositVariant->getId();
			$tier->setEcommerceDepositVariantId($depositVariantId);

			$balanceMinor = $tier->getPriceMinor() - $tier->getDepositMinor();
			$balanceVariant = $this->upsertVariant(
				$siteId,
				$productId,
				sprintf('EVT-%d-T%d-BAL', $event->getId() ?? 0, $tier->getId() ?? 0),
				sprintf('%s (Remaining Balance)', $tier->getName()),
				$balanceMinor,
				$tier->getCurrencyCode(),
				$tier->getTaxClassCode(),
				false,
			);
			$balanceVariantId = (int) $balanceVariant->getId();
			$tier->setEcommerceBalanceVariantId($balanceVariantId);
		}

		$this->entityManager->flush();

		return [
			'fullVariantId' => (int) $fullVariant->getId(),
			'depositVariantId' => $depositVariantId,
			'balanceVariantId' => $balanceVariantId,
		];
	}

	public function syncResourceToCatalog(BookableResource $resource): int
	{
		$siteId = (int) $resource->getSiteId();
		if (!$this->isCheckoutActive($siteId)) {
			throw new \DomainException('E-commerce checkout and catalog plugins must be active on this site.');
		}

		$product = $this->findOrCreateBackingProduct(
			$siteId,
			sprintf('evt-res-%d', $resource->getId() ?? 0),
			$resource->getName(),
			$resource->getCurrencyCode(),
			'standard',
		);
		$variant = $this->upsertVariant(
			$siteId,
			(int) $product->getId(),
			sprintf('EVT-RES-%d-FULL', $resource->getId() ?? 0),
			$resource->getName(),
			$resource->getPriceMinor(),
			$resource->getCurrencyCode(),
			'standard',
			true,
		);
		$resource->setEcommerceVariantId((int) $variant->getId());
		$this->entityManager->flush();

		return (int) $variant->getId();
	}

	/**
	 * Adds the authoritative variant to the user/guest cart and persists a durable
	 * `EventOrderLink` with expected quantity and amount to prevent cart-tampering
	 * underpayment bypasses. Mints a random guest cart token if none is supplied so
	 * anonymous visitors never collide on a shared `sha256('')` cart.
	 *
	 * @return array{cartId: int, checkoutUrl: string, guestCartToken: string|null}
	 */
	public function attachBookingToCart(
		EventBooking $booking,
		int $variantId,
		int $quantity,
		string $paymentPurpose,
		?int $userId,
		?string $guestCartToken,
	): array {
		$siteId = $booking->getSiteId();
		if (!$this->isCheckoutActive($siteId) || null === $this->cartService) {
			throw new \DomainException('Paid ticket checkout is unavailable because e-commerce checkout is not active on this site.');
		}

		$variant = $this->entityManager->find(ProductVariant::class, $variantId);
		if (null === $variant || $variant->getSiteId() !== $siteId || !$variant->isEnabled()) {
			throw new \DomainException('Backing e-commerce product variant is unavailable.');
		}

		$mintedGuestCartToken = null;
		if (null !== $userId) {
			$cart = $this->cartService->getOrCreateUserCart($siteId, $userId, $booking->getCurrencyCode());
		} else {
			$effectiveToken = null !== $guestCartToken && '' !== trim($guestCartToken) ? trim($guestCartToken) : '';
			if ('' === $effectiveToken) {
				$effectiveToken = bin2hex(random_bytes(32));
				$mintedGuestCartToken = $effectiveToken;
			}
			$cart = $this->cartService->getOrCreateGuestCart($siteId, $effectiveToken, $booking->getCurrencyCode());
		}

		$cartId = (int) $cart->getId();

		// Guard against CartService::addItem() silently merging quantities for identical variantIds.
		$existingCollision = $this->entityManager->createQueryBuilder()->
			select('l')->
			from(EventOrderLink::class, 'l')->
			where('l.siteId = :siteId AND l.cartId = :cartId AND l.expectedVariantId = :variantId AND l.orderId IS NULL')->
			setParameter('siteId', $siteId)->
			setParameter('cartId', $cartId)->
			setParameter('variantId', $variantId)->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		if (null !== $existingCollision) {
			throw new \DomainException('Your cart already has a pending booking for this ticket tier. Please complete or clear that booking first.');
		}

		$safeQuantity = max(1, $quantity);
		$unitPriceMinor = $variant->getPrice()->amountMinor;
		$this->cartService->addItem($cart, $variantId, $safeQuantity, $unitPriceMinor);

		$link = new EventOrderLink(
			siteId: $siteId,
			cartId: $cartId,
			bookingId: (int) $booking->getId(),
			paymentPurpose: $paymentPurpose,
			expectedVariantId: $variantId,
			expectedQuantity: $safeQuantity,
			expectedAmountMinor: $unitPriceMinor * $safeQuantity,
		);
		$this->entityManager->persist($link);
		$this->entityManager->flush();

		return [
			'cartId' => $cartId,
			'checkoutUrl' => '/checkout',
			'guestCartToken' => $mintedGuestCartToken,
		];
	}

	private function findOrCreateBackingProduct(
		int $siteId,
		string $slug,
		string $title,
		string $currencyCode,
		string $taxCategory,
	): Product {
		/** @var Product|null $product */
		$product = $this->entityManager->getRepository(Product::class)->findOneBy([
			'site' => $siteId,
			'slug' => strtolower($slug),
		]);
		if (null !== $product) {
			$product->setProperty('title', $title);
			$this->entityManager->flush();

			return $product;
		}

		$product = new Product();
		$product->setSiteId($siteId);
		$product->setProductKind(Product::KIND_VIRTUAL_DOWNLOADABLE);
		$product->setSlug($slug);
		$product->setBaseCurrency($currencyCode);
		$product->setTaxCategoryCode($taxCategory);
		$product->setProperty('title', $title);
		$this->entityManager->persist($product);
		$this->entityManager->flush();

		return $product;
	}

	private function upsertVariant(
		int $siteId,
		int $productId,
		string $sku,
		string $title,
		int $priceMinor,
		string $currencyCode,
		string $taxClass,
		bool $isDefault,
	): ProductVariant {
		/** @var ProductVariant|null $variant */
		$variant = $this->entityManager->getRepository(ProductVariant::class)->findOneBy([
			'siteId' => $siteId,
			'sku' => strtoupper($sku),
		]);
		if (null === $variant) {
			$variant = new ProductVariant($siteId, $productId, $sku, $priceMinor, $currencyCode);
			$this->entityManager->persist($variant);
		} else {
			$variant->setPrice(new Money($priceMinor, $currencyCode));
		}
		$variant->setTitle($title);
		$variant->setIsDefault($isDefault);
		$variant->setTaxClassCode($taxClass);
		// Single source of truth: EventOccurrenceTierStock owns capacity.
		$variant->setTrackInventory(false);
		$variant->setAllowBackorder(true);
		$variant->setEnabled(true);
		$this->entityManager->flush();

		return $variant;
	}
}
