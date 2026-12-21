<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Service;

use iikiti\Extension\EcommerceCore\Contract\ProductJsonLdContributorInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Builds schema.org Product + Offer JSON-LD and delegates enrichment (e.g., AggregateRating)
 * to tagged ProductJsonLdContributorInterface services.
 */
final class ProductJsonLdBuilder
{
	/** @var list<ProductJsonLdContributorInterface> */
	private array $contributors = [];

	/**
	 * @param iterable<ProductJsonLdContributorInterface> $contributors
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.product_jsonld_contributor')]
		iterable $contributors = [],
	) {
		foreach ($contributors as $contributor) {
			$this->contributors[] = $contributor;
		}
	}

	/**
	 * @param array<string, mixed>       $product
	 * @param list<array<string, mixed>> $variants
	 *
	 * @return array<string, mixed>
	 */
	public function build(int $siteId, int $productId, array $product, array $variants = [], bool $hidePrices = false): array
	{
		$schema = [
			'@context' => 'https://schema.org',
			'@type' => 'Product',
			'name' => is_string($product['title'] ?? null) ? $product['title'] : '',
		];

		if (is_string($product['description'] ?? null) && '' !== trim($product['description'])) {
			$schema['description'] = $product['description'];
		}

		$currency = is_string($product['baseCurrency'] ?? null) ? $product['baseCurrency'] : 'USD';
		if ([] !== $variants && !$hidePrices) {
			$offers = [];
			foreach ($variants as $variant) {
				if (($variant['priceHidden'] ?? false) === true || !isset($variant['priceMinor'])) {
					continue;
				}
				$priceMinor = is_int($variant['priceMinor']) ? $variant['priceMinor'] : 0;
				$offers[] = [
					'@type' => 'Offer',
					'sku' => is_string($variant['sku'] ?? null) ? $variant['sku'] : '',
					'priceCurrency' => $currency,
					'price' => Money::ofMinor(max(0, $priceMinor), $currency)->toMajorDecimalString(),
					'availability' => !isset($variant['inStock']) || true === $variant['inStock'] ?
						'https://schema.org/InStock' :
						'https://schema.org/OutOfStock',
				];
			}
			if ([] !== $offers) {
				$schema['offers'] = 1 === count($offers) ? $offers[0] : $offers;
			}
		}

		foreach ($this->contributors as $contributor) {
			$schema = $contributor->contribute($siteId, $productId, $schema);
		}

		return $schema;
	}

	/**
	 * Encodes JSON-LD safely for embedding inside <script type="application/ld+json">.
	 *
	 * @param array<string, mixed> $schema
	 */
	public function encode(array $schema): string
	{
		return json_encode(
			$schema,
			JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
		);
	}
}
