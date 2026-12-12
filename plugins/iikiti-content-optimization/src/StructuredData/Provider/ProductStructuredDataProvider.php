<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class ProductStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'product';
	}

	public function label(): string
	{
		return 'Product';
	}

	public function description(): string
	{
		return 'Product details with SKU, brand, pricing offers, availability, and ratings.';
	}

	public function schemaTypes(): array
	{
		return ['Product'];
	}

	public function supports(StructuredDataContext $context): bool
	{
		$type = $context->schemaType();
		if ('product' === $type) {
			return true;
		}

		return '' === $type && 'product' === $context->customContentTypeSlug();
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => 'Product',
			'@id' => $context->canonicalUrl.'#product',
			'name' => $name,
		];

		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}
		$sku = $this->str($data, 'sku', $context->entryStringProperty('sku'));
		if ('' !== $sku) {
			$node['sku'] = $sku;
		}
		$gtin = $this->str($data, 'gtin', $context->entryStringProperty('gtin'));
		if ('' !== $gtin) {
			$node['gtin'] = $gtin;
		}
		$brand = $this->str($data, 'brand', $context->entryStringProperty('brand'));
		if ('' !== $brand) {
			$node['brand'] = ['@type' => 'Brand', 'name' => $brand];
		}

		$offer = $this->buildOffer($data, $context);
		if (null !== $offer) {
			$node['offers'] = $offer;
		}

		$rating = $this->buildAggregateRating($data);
		if (null !== $rating) {
			$node['aggregateRating'] = $rating;
		}

		return [$node];
	}
}
