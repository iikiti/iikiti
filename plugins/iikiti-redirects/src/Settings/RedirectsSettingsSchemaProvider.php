<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class RedirectsSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-redirects',
				label: 'Redirects',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'autoCreateOnSlugChange', type: 'bool', label: 'Auto-Create Redirect on Slug Change', default: true, order: 10),
					new SettingsField(key: 'defaultStatusCode', type: 'select', label: 'Default HTTP Status Code', default: '301', options: [
						['value' => '301', 'label' => '301 Permanent'],
						['value' => '302', 'label' => '302 Temporary'],
						['value' => '307', 'label' => '307 Temporary (Preserve Method)'],
						['value' => '308', 'label' => '308 Permanent (Preserve Method)'],
					], order: 20),
					new SettingsField(key: 'log404s', type: 'bool', label: 'Log 404 Not Found Hits', default: true, order: 30),
					new SettingsField(key: 'retentionDays', type: 'int', label: '404 Log Retention (Days)', default: 30, min: 1, max: 365, order: 40),
				],
				pluginSlug: 'iikiti-redirects',
				description: 'URL redirect behavior and 404 monitoring settings.',
			),
		];
	}
}
