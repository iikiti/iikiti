<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class AiAuthoringSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-ai-authoring',
				label: 'AI Authoring',
				scopes: [SettingsScope::Application, SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable AI Authoring', default: false, order: 10),
					new SettingsField(key: 'provider', type: 'select', label: 'AI Provider', default: 'gemini', options: [
						['value' => 'gemini', 'label' => 'Google Gemini'],
						['value' => 'openai', 'label' => 'OpenAI'],
						['value' => 'anthropic', 'label' => 'Anthropic'],
					], order: 20),
					new SettingsField(key: 'model', type: 'string', label: 'Model Identifier', default: 'gemini-2.5-flash', order: 30),
					new SettingsField(key: 'apiKey', type: 'secret', label: 'Provider API Key', sensitive: true, order: 40),
					new SettingsField(key: 'maxTokens', type: 'int', label: 'Max Output Tokens', default: 4096, min: 256, max: 32768, order: 50),
				],
				pluginSlug: 'iikiti-ai-authoring',
				description: 'AI-assisted block authoring provider and model configuration.',
			),
		];
	}
}
