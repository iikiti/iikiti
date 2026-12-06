<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource\Delivery;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\GraphQl\Query;
use ApiPlatform\Metadata\GraphQl\QueryCollection;
use iikiti\CMS\State\Provider\Delivery\DeliveryMenuProvider;

#[ApiResource(
	shortName: 'DeliveryMenu',
	formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
	operations: [
		new GetCollection(
			uriTemplate: '/delivery/v1/menus',
			name: 'api_delivery_v1_menu_collection',
			provider: DeliveryMenuProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new Get(
			uriTemplate: '/delivery/v1/menus/location/{location}',
			name: 'api_delivery_v1_menu_by_location',
			provider: DeliveryMenuProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new Get(
			uriTemplate: '/delivery/v1/menus/{slug}',
			name: 'api_delivery_v1_menu_item',
			provider: DeliveryMenuProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
	graphQlOperations: [
		new Query(
			provider: DeliveryMenuProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new QueryCollection(
			provider: DeliveryMenuProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
)]
final class DeliveryMenuResource
{
	/** @param list<array<string,mixed>> $items */
	public function __construct(
		#[ApiProperty(identifier: true)]
		public string $slug = '',
		public string $id = '',
		public string $name = '',
		public ?string $location = null,
		public array $items = [],
	) {
	}
}
