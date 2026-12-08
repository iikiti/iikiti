<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class ConsentSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.consent-management',
				label: 'Consent Management',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Consent Banner', default: true, order: 10),
					new SettingsField(key: 'bannerTitle', type: 'string', label: 'Banner Title', default: 'Privacy Preferences', order: 20),
					new SettingsField(key: 'bannerMessage', type: 'text', label: 'Banner Message', default: 'We use cookies to improve your experience.', order: 30),
					new SettingsField(key: 'privacyPolicyUrl', type: 'url', label: 'Privacy Policy URL', default: '/privacy', order: 40),
					new SettingsField(key: 'respectDnt', type: 'bool', label: 'Respect Do Not Track / GPC', default: true, order: 50),
				],
				pluginSlug: 'consent-management',
				description: 'Cookie consent banner and privacy compliance settings.',
			),
		];
	}
}
