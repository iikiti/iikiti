<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Guards order self-cancel and address edits under the Order PESSIMISTIC_WRITE lock.
 */
#[AutoconfigureTag('iikiti.ecommerce.order_modification_guard')]
interface OrderModificationGuardInterface
{
	/**
	 * Returns null if the modification is allowed, or a machine-readable denial code.
	 */
	public function canModify(int $siteId, int $orderId, string $modificationType): ?string;
}
