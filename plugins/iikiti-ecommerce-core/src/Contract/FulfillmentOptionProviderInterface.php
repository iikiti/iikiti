<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Provides selectable checkout fulfillment options for a mode ('shipping' or 'pickup').
 */
#[AutoconfigureTag('iikiti.ecommerce.fulfillment_provider')]
interface FulfillmentOptionProviderInterface
{
	public function getMode(): string;

	/**
	 * @param array<string, mixed> $context
	 *
	 * @return array<string, mixed>
	 */
	public function getOptions(int $siteId, PriceableCartInterface $cart, array $context): array;
}
