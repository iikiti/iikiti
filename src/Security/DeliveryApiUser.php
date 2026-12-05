<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Authenticated principal for a site-scoped read-only Headless Delivery API token.
 *
 * Intentionally carries ONLY ROLE_NON_MEMBER (never a ROLE_* that inherits
 * ROLE_USER via Symfony's wildcard role hierarchy).
 */
final readonly class DeliveryApiUser implements UserInterface
{
	public function __construct(
		private int $siteId,
		private string $siteHost,
		private int $tokenId,
	) {
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSiteHost(): string
	{
		return $this->siteHost;
	}

	public function getTokenId(): int
	{
		return $this->tokenId;
	}

	/**
	 * Returns no roles so Symfony's `'ROLE_*': [ROLE_USER]` wildcard hierarchy
	 * can never elevate a delivery token to ROLE_USER. Access is granted
	 * exclusively by DeliveryAccessVoter checking `instanceof DeliveryApiUser`.
	 */
	public function getRoles(): array
	{
		return [];
	}

	public function getUserIdentifier(): string
	{
		return sprintf('delivery:%d:%d', $this->siteId, $this->tokenId);
	}

	public function eraseCredentials(): void
	{
	}
}
