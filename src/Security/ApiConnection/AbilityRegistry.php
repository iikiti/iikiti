<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\ApiConnection;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Central catalog of core and plugin API/MCP connection abilities and presets.
 */
final class AbilityRegistry
{
	/** @var list<array{key: string, label: string, group: string, requiresSudo: bool}> */
	private const array CORE_ABILITIES = [
		['key' => 'sites:read', 'label' => 'Read sites', 'group' => 'Sites', 'requiresSudo' => false],
		['key' => 'sites:write', 'label' => 'Create and edit sites', 'group' => 'Sites', 'requiresSudo' => true],
		['key' => 'sites:status', 'label' => 'Change site status / maintenance mode', 'group' => 'Sites', 'requiresSudo' => false],
		['key' => 'sites:database', 'label' => 'Configure and bootstrap site databases', 'group' => 'Sites', 'requiresSudo' => true],
		['key' => 'sites:delete', 'label' => 'Delete sites', 'group' => 'Sites', 'requiresSudo' => true],
		['key' => 'users:read', 'label' => 'Read users', 'group' => 'Users', 'requiresSudo' => false],
		['key' => 'users:write', 'label' => 'Create and edit users', 'group' => 'Users', 'requiresSudo' => true],
		['key' => 'users:delete', 'label' => 'Delete users', 'group' => 'Users', 'requiresSudo' => true],
		['key' => 'users:site_assign', 'label' => 'Assign users to sites', 'group' => 'Users', 'requiresSudo' => true],
		['key' => 'settings:site:read', 'label' => 'Read site settings', 'group' => 'Settings', 'requiresSudo' => false],
		['key' => 'settings:site:write', 'label' => 'Modify site settings', 'group' => 'Settings', 'requiresSudo' => false],
		['key' => 'settings:global:read', 'label' => 'Read global admin settings', 'group' => 'Settings', 'requiresSudo' => false],
		['key' => 'settings:global:write', 'label' => 'Modify global admin settings', 'group' => 'Settings', 'requiresSudo' => true],
		['key' => 'plugins:read', 'label' => 'Read plugins', 'group' => 'Plugins', 'requiresSudo' => false],
		['key' => 'plugins:activate', 'label' => 'Activate / deactivate plugins', 'group' => 'Plugins', 'requiresSudo' => false],
		['key' => 'plugins:configure', 'label' => 'Configure plugins', 'group' => 'Plugins', 'requiresSudo' => false],
		['key' => 'plugins:install', 'label' => 'Upload and install plugins', 'group' => 'Plugins', 'requiresSudo' => true],
		['key' => 'plugins:delete', 'label' => 'Remove / delete plugins', 'group' => 'Plugins', 'requiresSudo' => true],
		['key' => 'content:read', 'label' => 'Read site content', 'group' => 'Content', 'requiresSudo' => false],
		['key' => 'content:write', 'label' => 'Create and modify site content', 'group' => 'Content', 'requiresSudo' => false],
		['key' => 'content:publish', 'label' => 'Publish site content', 'group' => 'Content', 'requiresSudo' => false],
		['key' => 'content:delete', 'label' => 'Delete site content', 'group' => 'Content', 'requiresSudo' => false],
		['key' => 'mail:read', 'label' => 'Read email relays and logs', 'group' => 'Mail', 'requiresSudo' => false],
		['key' => 'mail:send', 'label' => 'Send outbound email', 'group' => 'Mail', 'requiresSudo' => false],
		['key' => 'mail:resend', 'label' => 'Resend emails', 'group' => 'Mail', 'requiresSudo' => false],
		['key' => 'mail:relays:write', 'label' => 'Add, modify, or remove email relays', 'group' => 'Mail', 'requiresSudo' => true],
		['key' => 'pipelines:read', 'label' => 'Read pipelines and runs', 'group' => 'Pipelines', 'requiresSudo' => false],
		['key' => 'pipelines:write', 'label' => 'Create and modify pipelines', 'group' => 'Pipelines', 'requiresSudo' => false],
		['key' => 'pipelines:publish', 'label' => 'Publish pipeline versions', 'group' => 'Pipelines', 'requiresSudo' => false],
		['key' => 'pipelines:delete', 'label' => 'Delete pipelines', 'group' => 'Pipelines', 'requiresSudo' => true],
		['key' => 'pipelines:replay', 'label' => 'Replay pipeline runs', 'group' => 'Pipelines', 'requiresSudo' => false],
		['key' => 'logs:audit:read', 'label' => 'Read audit logs', 'group' => 'Logs', 'requiresSudo' => false],
		['key' => 'logs:system:read', 'label' => 'Read system/application logs', 'group' => 'Logs', 'requiresSudo' => false],
		['key' => 'logs:mail:read', 'label' => 'Read email delivery logs', 'group' => 'Logs', 'requiresSudo' => false],
		['key' => 'connections:read', 'label' => 'Read API/MCP connections', 'group' => 'Connections', 'requiresSudo' => false],
		['key' => 'connections:write', 'label' => 'Create, rotate, or revoke API/MCP connections', 'group' => 'Connections', 'requiresSudo' => true],
	];

	/** @var list<array{key: string, label: string, group: string, requiresSudo: bool}>|null */
	private ?array $resolved = null;

	/** @param iterable<ApiAbilityProviderInterface> $providers */
	public function __construct(
		#[AutowireIterator('iikiti.api.ability_provider')]
		private readonly iterable $providers = [],
	) {
	}

	/** @return list<array{key: string, label: string, group: string, requiresSudo: bool}> */
	public function all(): array
	{
		if (null !== $this->resolved) {
			return $this->resolved;
		}

		$abilities = [];
		foreach (self::CORE_ABILITIES as $entry) {
			$abilities[$entry['key']] = $entry;
		}
		foreach ($this->providers as $provider) {
			foreach ($provider->getAbilities() as $entry) {
				$abilities[$entry['key']] = [
					'key' => $entry['key'],
					'label' => $entry['label'],
					'group' => $entry['group'],
					'requiresSudo' => $entry['requiresSudo'] ?? false,
				];
			}
		}

		return $this->resolved = array_values($abilities);
	}

	/** @return array<string, list<string>> */
	public function presets(): array
	{
		return [
			'read_only' => ['*:read'],
			'content_editor' => ['content:read', 'content:write', 'content:publish', 'sites:read', 'settings:site:read'],
			'site_operator' => [
				'sites:read',
				'sites:status',
				'settings:site:read',
				'settings:site:write',
				'content:read',
				'content:write',
				'content:publish',
				'mail:read',
				'mail:resend',
				'pipelines:read',
				'pipelines:write',
				'pipelines:publish',
				'logs:audit:read',
				'logs:mail:read',
			],
			'full_admin' => [
				'*:read',
				'*:write',
				'*:status',
				'*:publish',
				'*:delete',
				'*:database',
				'*:site_assign',
				'*:activate',
				'*:configure',
				'*:install',
				'*:send',
				'*:resend',
				'*:replay',
			],
		];
	}

	public function requiresSudo(string $ability): bool
	{
		foreach ($this->all() as $entry) {
			if ($entry['key'] === $ability) {
				return $entry['requiresSudo'];
			}
		}

		return false;
	}

	/**
	 * Returns all concrete sudo-flagged abilities matched by the given ability patterns.
	 *
	 * @param list<string> $patterns
	 *
	 * @return list<string>
	 */
	public function extractSudoAbilities(array $patterns): array
	{
		$matched = [];
		foreach ($this->all() as $entry) {
			if (!$entry['requiresSudo']) {
				continue;
			}
			foreach ($patterns as $pattern) {
				if (AbilityMatcher::patternMatches($pattern, $entry['key'])) {
					$matched[$entry['key']] = true;
					break;
				}
			}
		}

		return array_keys($matched);
	}
}
