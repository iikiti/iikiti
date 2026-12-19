<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource\Delivery;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\GraphQl\Query;
use iikiti\CMS\State\Provider\Delivery\DeliveryAssetProvider;

#[ApiResource(
	shortName: 'DeliveryAsset',
	formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
	operations: [
		new GetCollection(
			uriTemplate: '/delivery/v1/assets',
			name: 'api_delivery_v1_asset_collection',
			provider: DeliveryAssetProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
		new Get(
			uriTemplate: '/delivery/v1/assets/{id}',
			name: 'api_delivery_v1_asset_item',
			provider: DeliveryAssetProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
	graphQlOperations: [
		new Query(
			provider: DeliveryAssetProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
)]
final class DeliveryAssetResource
{
	/**
	 * @param array<string,mixed>       $focalPoint
	 * @param list<array<string,mixed>> $sources
	 */
	public function __construct(
		#[ApiProperty(identifier: true)]
		public string $id = '',
		public string $publicToken = '',
		public ?string $mimeType = null,
		public ?int $width = null,
		public ?int $height = null,
		public array $focalPoint = [],
		public ?string $dominantColor = null,
		public ?string $blurhash = null,
		public ?string $alt = null,
		public ?string $caption = null,
		public ?string $url = null,
		public array $sources = [],
		public string $srcset = '',
		public string $sizes = '100vw',
	) {
	}
}
