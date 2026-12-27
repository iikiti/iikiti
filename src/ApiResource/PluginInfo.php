<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use iikiti\CMS\State\Provider\PluginProvider;

/**
 * Read model describing an installed plugin for the admin API.
 */
#[ApiResource(
	graphQlOperations: [],
	operations: [
		new GetCollection(
			uriTemplate: '/admin/plugins',
			name: 'admin_plugins_list',
			provider: PluginProvider::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
		new Get(
			uriTemplate: '/admin/plugins/{slug}',
			name: 'admin_plugin_get',
			provider: PluginProvider::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
	],
)]
class PluginInfo
{
	/**
	 * @param list<string>                                                                                                   $activeSites
	 * @param array<string,mixed>                                                                                            $capabilities
	 * @param list<string>                                                                                                   $actions
	 * @param list<string>                                                                                                   $actionConflicts
	 * @param list<string>                                                                                                   $tags
	 * @param array<string,mixed>                                                                                            $privacy
	 * @param array<string,array<string,mixed>>                                                                              $permissions
	 * @param list<array{type: string, name: string, destination: string, description: string}>                              $outboundChannels
	 * @param list<string>                                                                                                   $auditActions
	 * @param array<string,string>                                                                                           $dependencies
	 * @param array<string,string>                                                                                           $composerRequire
	 * @param array<string,string>                                                                                           $npmRequire
	 * @param list<string>                                                                                                   $secondaryCategories
	 * @param list<array{plugin: string, pluginName: string, category: string, candidateRole: string, existingRole: string}> $categoryWarnings
	 * @param array<string,mixed>|null                                                                                       $externalSource
	 */
	public function __construct(
		public string $slug = '',
		public string $name = '',
		public string $version = '',
		public string $edition = 'standard',
		public string $source = 'manual',
		public string $state = 'published',
		public bool $installed = true,
		public bool $active = false,
		public array $activeSites = [],
		public ?string $description = null,
		public array $capabilities = [],
		public array $actions = [],
		public array $actionConflicts = [],
		public bool $builtIn = false,
		public bool $required = false,
		public bool $removable = true,
		public string $activationMode = 'opt_in',
		public string $scope = 'site',
		public string $kind = 'plugin',
		public string $category = '',
		public array $tags = [],
		public array $privacy = [],
		public array $permissions = [],
		public array $outboundChannels = [],
		public array $auditActions = [],
		public array $dependencies = [],
		public array $composerRequire = [],
		public array $npmRequire = [],
		public ?string $signedBy = null,
		public ?string $installedAt = null,
		public string $primaryCategory = '',
		public array $secondaryCategories = [],
		public array $categoryWarnings = [],
		public ?array $externalSource = null,
		public bool $unmonitoredExternal = false,
		public bool $externalSourcesEnabled = false,
	) {
	}
}
