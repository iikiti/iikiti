<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Entity\CartItem;

final class CartService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function getOrCreateUserCart(int $siteId, int $userId, string $currencyCode = 'USD'): Cart
	{
		/** @var Cart|null $cart */
		$cart = $this->entityManager->getRepository(Cart::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if (null !== $cart) {
			return $cart;
		}

		$cart = new Cart($siteId, $currencyCode, $userId, null);
		$this->entityManager->persist($cart);
		$this->entityManager->flush();

		return $cart;
	}

	public function getOrCreateGuestCart(int $siteId, string $rawGuestToken, string $currencyCode = 'USD'): Cart
	{
		$tokenHash = hash('sha256', $rawGuestToken);
		/** @var Cart|null $cart */
		$cart = $this->entityManager->getRepository(Cart::class)->findOneBy([
			'siteId' => $siteId,
			'guestTokenHash' => $tokenHash,
		]);
		if (null !== $cart) {
			return $cart;
		}

		$cart = new Cart($siteId, $currencyCode, null, $tokenHash);
		$this->entityManager->persist($cart);
		$this->entityManager->flush();

		return $cart;
	}

	public function addItem(Cart $cart, int $variantId, int $quantity, int $unitPriceMinor): CartItem
	{
		$cartId = $cart->getId();
		if (null === $cartId) {
			throw new \InvalidArgumentException('Cart must be persisted before adding items.');
		}

		/** @var CartItem|null $existing */
		$existing = $this->entityManager->getRepository(CartItem::class)->findOneBy([
			'cartId' => $cartId,
			'variantId' => $variantId,
		]);
		if (null !== $existing) {
			$existing->setQuantity($existing->getQuantity() + $quantity);
			$existing->setUnitPriceMinor($unitPriceMinor);
			$this->entityManager->flush();

			return $existing;
		}

		$item = new CartItem($cartId, $variantId, $quantity, $unitPriceMinor);
		$this->entityManager->persist($item);
		$this->entityManager->flush();

		return $item;
	}

	/**
	 * @return list<CartItem>
	 */
	public function getItems(Cart $cart): array
	{
		$cartId = $cart->getId();
		if (null === $cartId) {
			return [];
		}

		/** @var list<CartItem> $items */
		$items = $this->entityManager->getRepository(CartItem::class)->findBy(['cartId' => $cartId]);

		return $items;
	}
}
