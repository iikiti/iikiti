<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class ContentOptimizationSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-content-optimization',
				label: 'Content Optimization & SEO',
				scopes: [SettingsScope::Application, SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable SEO Analysis', default: true, order: 10),
					new SettingsField(key: 'titleSeparator', type: 'string', label: 'Title Separator', default: ' | ', order: 20),
					new SettingsField(key: 'defaultRobots', type: 'string', label: 'Default Robots Meta', default: 'index, follow', order: 30),
					new SettingsField(key: 'enableSitemap', type: 'bool', label: 'Enable XML Sitemap', default: true, order: 40),
					new SettingsField(key: 'enableOpenGraph', type: 'bool', label: 'Enable OpenGraph Tags', default: true, order: 50),
					new SettingsField(key: 'enableLlmsTxt', type: 'bool', label: 'Enable /llms.txt', default: true, order: 60),
					new SettingsField(key: 'enableLlmsFullTxt', type: 'bool', label: 'Enable /llms-full.txt', default: false, order: 70),
				],
				pluginSlug: 'iikiti-content-optimization',
				description: 'SEO metadata, sitemap, and OpenGraph optimization settings.',
			),
		];
	}
}
