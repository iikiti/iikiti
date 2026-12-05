<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource\Delivery;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\GraphQl\Query;
use ApiPlatform\Metadata\GraphQl\QueryCollection;
use iikiti\CMS\State\Provider\Delivery\DeliveryTaxonomyProvider;

#[ApiResource(
	shortName: 'DeliveryTaxonomy',
	formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
	operations: [
		new GetCollection(
			uriTemplate: '/delivery/v1/taxonomies',
			name: 'api_delivery_v1_taxonomy_collection',
			provider: DeliveryTaxonomyProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new Get(
			uriTemplate: '/delivery/v1/taxonomies/{slug}',
			name: 'api_delivery_v1_taxonomy_item',
			provider: DeliveryTaxonomyProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
	graphQlOperations: [
		new Query(
			provider: DeliveryTaxonomyProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new QueryCollection(
			provider: DeliveryTaxonomyProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
)]
final class DeliveryTaxonomyResource
{
	/** @param list<array<string,mixed>> $terms */
	public function __construct(
		#[ApiProperty(identifier: true)]
		public string $slug = '',
		public string $id = '',
		public string $name = '',
		public array $terms = [],
	) {
	}
}
