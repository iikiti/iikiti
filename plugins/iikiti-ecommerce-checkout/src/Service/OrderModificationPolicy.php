<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;

/**
 * Fail-closed policy governing post-order self-service modifications
 * (address change, payment change/retry, self-cancel) within the admin-configured window.
 */
final readonly class OrderModificationPolicy
{
	public const ACTION_ADDRESS = 'address';
	public const ACTION_PAYMENT = 'payment';
	public const ACTION_CANCEL = 'cancel';

	public function isWithinWindow(Order $order, StoreSettings $settings, ?\DateTimeImmutable $now = null): bool
	{
		if ($order->getSiteId() !== $settings->getSiteId()) {
			return false;
		}

		$windowMinutes = $settings->getOrderModificationWindowMinutes();
		if ($windowMinutes <= 0) {
			return false;
		}

		$deadline = $order->getCreatedAt()->modify(sprintf('+%d minutes', $windowMinutes));

		return ($now ?? new \DateTimeImmutable()) <= $deadline;
	}

	public function canModify(
		Order $order,
		StoreSettings $settings,
		string $action,
		bool $hasPackedOrShippedShipment,
		bool $hasDigitalItems,
		bool $hasDownloadedDigitalItems,
		?\DateTimeImmutable $now = null,
	): bool {
		if (!$this->isWithinWindow($order, $settings, $now)) {
			return false;
		}

		if ($hasPackedOrShippedShipment) {
			return false;
		}

		$state = $order->getState();

		return match ($action) {
			self::ACTION_ADDRESS => $settings->isAllowOrderAddressChange() &&
				in_array($state, [Order::STATE_AWAITING_PAYMENT, Order::STATE_PAYMENT_FAILED, Order::STATE_PAID], true),
			// Strictly disallow payment-method changes on already-paid orders to prevent double charges.
			self::ACTION_PAYMENT => $settings->isAllowOrderPaymentChange() &&
				in_array($state, [Order::STATE_AWAITING_PAYMENT, Order::STATE_PAYMENT_FAILED], true),
			self::ACTION_CANCEL => $settings->isAllowOrderSelfCancel() &&
				in_array($state, [Order::STATE_AWAITING_PAYMENT, Order::STATE_PAYMENT_FAILED, Order::STATE_PAID], true) &&
				!$hasDownloadedDigitalItems &&
				(!$hasDigitalItems || $settings->isAllowDigitalOrderSelfCancel()),
			default => false,
		};
	}
}
