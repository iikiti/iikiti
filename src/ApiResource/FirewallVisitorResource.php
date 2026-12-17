<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use iikiti\CMS\State\Provider\FirewallVisitorProvider;

/**
 * Aggregated visitor IP addresses and background-resolved hostnames observed by the firewall.
 */
#[ApiResource(
	graphQlOperations: [],
	formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
	operations: [
		new GetCollection(
			uriTemplate: '/admin/security/firewall/visitors',
			name: 'admin_firewall_visitors_get',
			provider: FirewallVisitorProvider::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
		new GetCollection(
			uriTemplate: '/site/{siteId}/security/firewall/visitors',
			name: 'site_firewall_visitors_get',
			provider: FirewallVisitorProvider::class,
			security: 'is_granted("ROLE_SITE_MANAGER")',
		),
	],
)]
final class FirewallVisitorResource
{
	/**
	 * @param list<string>|null $ipChain
	 */
	public function __construct(
		#[ApiProperty(identifier: true)]
		public int|string|null $id = null,
		public int|string $siteId = 0,
		public string $ipAddress = '',
		public ?array $ipChain = null,
		public ?string $hostname = null,
		public string $hostnameStatus = 'pending',
		public bool $hostnameVerified = false,
		public ?string $hostnameResolvedAt = null,
		public ?string $firstSeenAt = null,
		public ?string $lastSeenAt = null,
		public int $hitCount = 1,
		public ?string $lastPath = null,
		public ?string $lastMethod = null,
		public string $lastAction = 'allow',
	) {
	}
}
