<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class ServiceStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'service';
	}

	public function label(): string
	{
		return 'Service';
	}

	public function description(): string
	{
		return 'Service offering with service type, provider, area served, and pricing.';
	}

	public function schemaTypes(): array
	{
		return ['Service'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => 'Service',
			'@id' => $context->canonicalUrl.'#service',
			'name' => $name,
			'url' => $context->canonicalUrl,
		];
		$serviceType = $this->str($data, 'serviceType');
		if ('' !== $serviceType) {
			$node['serviceType'] = $serviceType;
		}
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		$providerName = $this->str($data, 'providerName', $context->siteName);
		if ('' !== $providerName) {
			$node['provider'] = ['@type' => 'Organization', 'name' => $providerName];
		}
		$areaServed = $this->str($data, 'areaServed');
		if ('' !== $areaServed) {
			$node['areaServed'] = $areaServed;
		}
		$offer = $this->buildOffer($data, $context);
		if (null !== $offer) {
			$node['offers'] = $offer;
		}

		return [$node];
	}
}
