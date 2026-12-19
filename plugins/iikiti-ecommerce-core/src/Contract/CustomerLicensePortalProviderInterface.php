<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Soft SPI implemented by iikiti-ecommerce-licensing and lazily injected into
 * iikiti-customer-portal via nullable #[AutowireServiceClosure] so the portal
 * maintains zero hard dependency on the licensing plugin.
 */
interface CustomerLicensePortalProviderInterface
{
	/**
	 * Returns masked customer license summaries scoped to the given site and user.
	 * Must never include decrypted license keys or raw secrets.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listCustomerLicenses(int $siteId, int $userId): array;
}
