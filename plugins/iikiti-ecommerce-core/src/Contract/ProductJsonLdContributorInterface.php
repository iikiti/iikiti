<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Allows companion plugins (e.g., product reviews) to enrich schema.org Product JSON-LD output.
 */
#[AutoconfigureTag('iikiti.ecommerce.product_jsonld_contributor')]
interface ProductJsonLdContributorInterface
{
	/**
	 * @param array<string, mixed> $schema
	 *
	 * @return array<string, mixed>
	 */
	public function contribute(int $siteId, int $productId, array $schema): array;
}
