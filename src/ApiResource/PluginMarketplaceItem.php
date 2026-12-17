<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use iikiti\CMS\State\Provider\PluginMarketplaceProvider;

/**
 * Admin API read model for the In-App Plugin & Theme Marketplace catalog.
 */
#[ApiResource(
	graphQlOperations: [],
	operations: [
		new Get(
			uriTemplate: '/admin/plugins/marketplace',
			name: 'admin_plugin_marketplace_list',
			provider: PluginMarketplaceProvider::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
		new Get(
			uriTemplate: '/admin/plugins/marketplace/{slug}',
			name: 'admin_plugin_marketplace_get',
			provider: PluginMarketplaceProvider::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
	],
)]
class PluginMarketplaceItem
{
	/**
	 * @param list<array<string, mixed>> $items
	 * @param array<string, mixed>       $meta
	 * @param array<string, mixed>|null  $item
	 */
	public function __construct(
		public array $items = [],
		public array $meta = [],
		public ?array $item = null,
	) {
	}
}
