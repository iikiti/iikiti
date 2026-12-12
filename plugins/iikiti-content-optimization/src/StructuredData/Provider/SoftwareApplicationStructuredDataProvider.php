<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class SoftwareApplicationStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'software_application';
	}

	public function label(): string
	{
		return 'Software Application';
	}

	public function description(): string
	{
		return 'SoftwareApplication with category, OS, version, pricing, and ratings.';
	}

	public function schemaTypes(): array
	{
		return ['SoftwareApplication'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => 'SoftwareApplication',
			'@id' => $context->canonicalUrl.'#software',
			'name' => $name,
			'url' => $context->canonicalUrl,
		];
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		foreach (['applicationCategory', 'operatingSystem', 'softwareVersion'] as $field) {
			$val = $this->str($data, $field);
			if ('' !== $val) {
				$node[$field] = $val;
			}
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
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
