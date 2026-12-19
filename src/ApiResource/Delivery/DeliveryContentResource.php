<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource\Delivery;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\GraphQl\Query;
use ApiPlatform\Metadata\GraphQl\QueryCollection;
use iikiti\CMS\State\Provider\Delivery\DeliveryContentProvider;

#[ApiResource(
	shortName: 'DeliveryContent',
	formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
	operations: [
		new GetCollection(
			uriTemplate: '/delivery/v1/content',
			name: 'api_delivery_v1_content_collection',
			provider: DeliveryContentProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new Get(
			uriTemplate: '/delivery/v1/content/{id}',
			name: 'api_delivery_v1_content_item',
			provider: DeliveryContentProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
	graphQlOperations: [
		new Query(
			provider: DeliveryContentProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new QueryCollection(
			provider: DeliveryContentProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
)]
final class DeliveryContentResource
{
	/**
	 * @param list<string>                             $availableLocales
	 * @param array<string,mixed>                      $properties
	 * @param list<array<string,mixed>>                $blocks
	 * @param array<string, list<array<string,mixed>>> $regions
	 * @param array<string,mixed>                      $included
	 * @param array<string,mixed>                      $seo
	 */
	public function __construct(
		#[ApiProperty(identifier: true)]
		public string $id = '',
		public string $type = 'page',
		public ?string $contentType = null,
		public ?string $path = null,
		public ?string $locale = null,
		public array $availableLocales = [],
		public string $title = '',
		public array $properties = [],
		public array $blocks = [],
		public array $regions = [],
		public array $seo = [],
		public array $included = [],
		public ?string $publishedAt = null,
		public ?string $updatedAt = null,
	) {
	}
}
