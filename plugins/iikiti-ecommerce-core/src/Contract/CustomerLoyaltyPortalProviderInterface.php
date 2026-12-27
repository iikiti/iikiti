<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Soft SPI implemented by iikiti-ecommerce-loyalty and lazily injected into
 * iikiti-customer-portal via nullable #[AutowireServiceClosure] so the portal
 * maintains zero hard dependency on the loyalty plugin.
 */
interface CustomerLoyaltyPortalProviderInterface
{
	/**
	 * Returns sanitized customer loyalty summary, tier status, expiring-soon points,
	 * recent ledger entries, tier history, and birthday opt-in state for the given site/user.
	 * Must never include raw secrets or unnecessary PII.
	 *
	 * @return array<string, mixed>|null
	 */
	public function getCustomerLoyaltySummary(int $siteId, int $userId, int $ledgerLimit = 20): ?array;
}
