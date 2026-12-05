<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\State\Processor\PluginConfigurationProcessor;
use Symfony\Bridge\Doctrine\Validator\Constraints\EntityExists;
use Symfony\Component\Validator\Constraints as Assert;

/** Narrow administrative actions for per-site plugin configuration. */
#[ApiResource(
	graphQlOperations: [],
	operations: [
		new Post(
			uriTemplate: '/admin/plugins/configure',
			name: 'admin_plugin_configure',
			processor: PluginConfigurationProcessor::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
		new Post(
			uriTemplate: '/admin/plugins/migrate-configuration',
			name: 'admin_plugin_migrate_configuration',
			processor: PluginConfigurationProcessor::class,
			security: 'is_granted("ROLE_ADMIN")',
		),
	],
)]
class PluginConfigurationOperation
{
	/**
	 * @param list<string>        $set
	 * @param list<string>        $unset
	 * @param array<string,mixed> $configuration
	 * @param array<string,mixed> $result
	 */
	public function __construct(
		public string $slug = '',
		#[Assert\Sequentially([
			new Assert\Regex('/^[1-9]\d{0,18}$/', message: 'Site ID must be a positive integer.'),
			new Assert\LessThanOrEqual(PHP_INT_MAX, message: 'Site ID must be a positive integer.'),
			new EntityExists(entityClass: Site::class),
		])]
		public ?string $siteId = null,
		public array $set = [],
		public array $unset = [],
		public array $configuration = [],
		public bool $success = false,
		public ?string $message = null,
		public array $result = [],
	) {
	}
}
