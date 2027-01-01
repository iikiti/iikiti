<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Settings\Schema\RuntimeVisibility;
use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;

/**
 * Compiles optional declarative `"settings"` blocks from installed plugin
 * `plugin.json` manifests into standardized {@see SettingsSchema} definitions.
 */
final readonly class ManifestSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	public function __construct(
		private ?PluginManager $pluginManager = null,
	) {
	}

	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		if (null === $this->pluginManager) {
			return [];
		}

		$schemas = [];
		foreach ($this->pluginManager->getInstalled() as $slug => $plugin) {
			$manifestPath = rtrim($plugin['path'], '/').'/plugin.json';
			if (!is_file($manifestPath)) {
				continue;
			}
			$rawJson = @file_get_contents($manifestPath);
			if (!is_string($rawJson)) {
				continue;
			}
			$decoded = json_decode($rawJson, true);
			if (!is_array($decoded) || !is_array($decoded['settings'] ?? null)) {
				continue;
			}
			$cfg = $decoded['settings'];
			$rawFields = is_array($cfg['fields'] ?? null) ? $cfg['fields'] : [];
			if ([] === $rawFields) {
				continue;
			}

			$scopes = [];
			foreach ((array) ($cfg['scopes'] ?? ['site']) as $s) {
				$parsed = SettingsScope::tryFromString(is_string($s) ? $s : null);
				if (null !== $parsed) {
					$scopes[] = $parsed;
				}
			}
			if ([] === $scopes) {
				$scopes = [SettingsScope::Site];
			}

			$sections = [];
			foreach ((array) ($cfg['sections'] ?? []) as $sec) {
				if (is_array($sec)) {
					$sections[] = SettingsSection::fromArray($sec);
				}
			}

			$fields = [];
			foreach ($rawFields as $f) {
				if (is_array($f) && is_string($f['key'] ?? null) && '' !== trim($f['key'])) {
					$fields[] = SettingsField::fromArray($f);
				}
			}
			if ([] === $fields) {
				continue;
			}

			$namespace = is_string($cfg['namespace'] ?? null) && '' !== trim($cfg['namespace']) ?
				trim($cfg['namespace']) :
				'plugin.'.$slug;

			$defaultLabel = $plugin['manifest']->name.' Settings';

			$schemas[] = new SettingsSchema(
				namespace: $namespace,
				label: is_string($cfg['label'] ?? null) && '' !== trim($cfg['label']) ? trim($cfg['label']) : $defaultLabel,
				scopes: $scopes,
				fields: $fields,
				pluginSlug: $slug,
				description: is_string($cfg['description'] ?? null) ? $cfg['description'] : null,
				requiredRoles: is_array($cfg['requiredRoles'] ?? null) ? array_values(array_filter($cfg['requiredRoles'], 'is_string')) : ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'],
				sections: $sections,
				runtimeVisibility: RuntimeVisibility::tryFromNullable(is_string($cfg['runtime_visibility'] ?? null) ? $cfg['runtime_visibility'] : null) ?? RuntimeVisibility::None,
			);
		}

		return $schemas;
	}
}
