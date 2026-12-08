<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

final class SettingsSchemaRegistry implements ResetInterface
{
	/** @var array<string,SettingsSchema>|null */
	private ?array $schemas = null;

	/**
	 * @param iterable<SettingsSchemaProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.settings_schema')]
		private readonly iterable $providers = [],
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->schemas = null;
	}

	/**
	 * @return list<SettingsSchema>
	 */
	public function all(
		?SettingsScope $scope = null,
		bool $activePluginsOnly = true,
		?Site $site = null,
		?Application $application = null,
	): array {
		$all = $this->load();
		$out = [];
		foreach ($all as $schema) {
			if (null !== $scope && !$schema->supportsScope($scope)) {
				continue;
			}
			if ($activePluginsOnly && !$this->isPluginActive($schema, $site, $application)) {
				continue;
			}
			$out[] = $schema;
		}

		usort($out, static fn (SettingsSchema $a, SettingsSchema $b): int => strcmp($a->label, $b->label));

		return $out;
	}

	public function get(
		string $namespace,
		bool $requireActivePlugin = true,
		?Site $site = null,
		?Application $application = null,
	): ?SettingsSchema {
		$schema = $this->load()[$namespace] ?? null;
		if (null === $schema) {
			return null;
		}
		if ($requireActivePlugin && !$this->isPluginActive($schema, $site, $application)) {
			return null;
		}

		return $schema;
	}

	private function isPluginActive(SettingsSchema $schema, ?Site $site, ?Application $application): bool
	{
		if (null === $schema->pluginSlug || null === $this->activationChecker) {
			return true;
		}
		if (null !== $site) {
			return $this->activationChecker->isActiveForSite($schema->pluginSlug, $site);
		}
		if (null !== $application) {
			return $this->activationChecker->isActiveForApplication($schema->pluginSlug, $application);
		}

		return $this->activationChecker->isActive($schema->pluginSlug);
	}

	/** @return array<string,SettingsSchema> */
	private function load(): array
	{
		if (null !== $this->schemas) {
			return $this->schemas;
		}
		$map = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getSettingsSchemas() as $schema) {
				if (isset($map[$schema->namespace])) {
					throw new \LogicException(sprintf('Duplicate settings schema namespace "%s".', $schema->namespace));
				}
				$map[$schema->namespace] = $schema;
			}
		}
		$this->schemas = $map;

		return $this->schemas;
	}
}
