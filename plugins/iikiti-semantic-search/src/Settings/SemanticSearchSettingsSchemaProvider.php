<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class SemanticSearchSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-semantic-search',
				label: 'Semantic Search',
				scopes: [SettingsScope::Application, SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Semantic Search', default: false, order: 10),
					new SettingsField(key: 'provider', type: 'string', label: 'Embedding Provider', default: 'gemini', order: 20),
					new SettingsField(key: 'model', type: 'string', label: 'Embedding Model', default: 'text-embedding-004', order: 30),
					new SettingsField(key: 'apiKey', type: 'secret', label: 'Embedding API Key', sensitive: true, order: 40),
					new SettingsField(key: 'hybridWeight', type: 'float', label: 'Semantic Blend Weight', default: 0.5, min: 0.0, max: 1.0, order: 50),
				],
				pluginSlug: 'iikiti-semantic-search',
				description: 'Vector embedding and hybrid semantic search settings.',
			),
		];
	}
}
