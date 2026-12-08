<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class DamEnrichmentSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-dam-enrichment',
				label: 'DAM AI Enrichment',
				scopes: [SettingsScope::Application, SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Automatic Enrichment', default: false, order: 10),
					new SettingsField(key: 'provider', type: 'string', label: 'Vision Provider', default: 'gemini', order: 20),
					new SettingsField(key: 'apiKey', type: 'secret', label: 'Vision API Key', sensitive: true, order: 30),
					new SettingsField(key: 'generateAltText', type: 'bool', label: 'Generate Alt Text', default: true, order: 40),
					new SettingsField(key: 'generateTags', type: 'bool', label: 'Generate Tags', default: true, order: 50),
				],
				pluginSlug: 'iikiti-dam-enrichment',
				description: 'Automated digital asset alt-text and tag enrichment configuration.',
			),
		];
	}
}
