<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.address_autocomplete')]
interface AddressAutocompleteProviderInterface
{
	public function getCode(): string;

	public function getPriority(): int;

	public function supports(int $siteId, ?string $countryCode): bool;

	/**
	 * @return list<AddressSuggestion>
	 */
	public function suggest(int $siteId, string $query, ?string $countryCode, ?int $userId, int $limit = 5): array;
}
