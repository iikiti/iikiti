<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.erp_sync_adapter')]
interface InventorySyncAdapterInterface
{
	public function getCode(): string;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function syncInventory(int $siteId, array $payload): void;

	/**
	 * @param array<string, mixed> $orderPayload
	 */
	public function syncOrder(int $siteId, array $orderPayload): void;
}
