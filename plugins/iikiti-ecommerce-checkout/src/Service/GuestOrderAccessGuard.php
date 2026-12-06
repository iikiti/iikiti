<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCheckout\Entity\Order;

/**
 * Prevents guest order IDOR by requiring either an authenticated User matching
 * order.userId + order.siteId or a non-expired, high-entropy guest access token
 * verified in constant time (never allowing guest fallback on user-owned orders).
 */
final readonly class GuestOrderAccessGuard
{
	public function mintToken(): string
	{
		return bin2hex(random_bytes(32));
	}

	public function hashToken(#[\SensitiveParameter] string $rawToken): string
	{
		return hash('sha256', trim($rawToken));
	}

	public function canAccess(
		Order $order,
		int $resolvedSiteId,
		?int $authenticatedUserId,
		#[\SensitiveParameter]
		?string $rawGuestToken = null,
		?\DateTimeImmutable $now = null,
	): bool {
		if ($resolvedSiteId <= 0 || $order->getSiteId() !== $resolvedSiteId) {
			return false;
		}

		if (null !== $order->getUserId()) {
			return null !== $authenticatedUserId && $authenticatedUserId > 0 && $order->getUserId() === $authenticatedUserId;
		}

		$storedHash = $order->getGuestAccessTokenHash();
		if (null === $storedHash || null === $rawGuestToken || '' === trim($rawGuestToken)) {
			return false;
		}

		$expiresAt = $order->getGuestAccessTokenExpiresAt();
		if (null !== $expiresAt && $expiresAt <= ($now ?? new \DateTimeImmutable())) {
			return false;
		}

		return hash_equals($storedHash, $this->hashToken($rawGuestToken));
	}
}
