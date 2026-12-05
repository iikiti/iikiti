<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource\Delivery;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GraphQl\Query;
use iikiti\CMS\State\Provider\Delivery\DeliverySiteProvider;

#[ApiResource(
	shortName: 'DeliverySite',
	formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
	operations: [
		new Get(
			uriTemplate: '/delivery/v1/site',
			name: 'api_delivery_v1_site',
			provider: DeliverySiteProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
	graphQlOperations: [
		new Query(
			name: 'deliverySite',
			provider: DeliverySiteProvider::class,
			security: "is_granted('DELIVERY_READ')",
		),
	],
)]
final class DeliverySiteResource
{
	/** @param list<string> $locales */
	public function __construct(
		#[ApiProperty(identifier: true)]
		public string $id = '',
		public string $name = '',
		public ?string $defaultLocale = null,
		public array $locales = [],
		public ?string $homeContentId = null,
	) {
	}
}
