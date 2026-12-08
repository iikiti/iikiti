<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class AkismetSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-spam-akismet',
				label: 'Akismet Spam Protection',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Akismet Verification', default: false, order: 10),
					new SettingsField(key: 'apiKey', type: 'secret', label: 'Akismet API Key', sensitive: true, order: 20),
					new SettingsField(key: 'blogUrl', type: 'url', label: 'Registered Blog / Site URL', default: '', order: 30),
					new SettingsField(key: 'failMode', type: 'select', label: 'Failure Mode', default: 'open', options: [
						['value' => 'open', 'label' => 'Fail Open'],
						['value' => 'closed', 'label' => 'Fail Closed'],
					], order: 40),
					new SettingsField(key: 'sendFeedback', type: 'bool', label: 'Submit Spam/Ham Feedback', default: true, order: 50),
					new SettingsField(key: 'firewallStrikeOnFail', type: 'bool', label: 'Record Firewall Strike on Spam', default: true, order: 60),
					new SettingsField(key: 'testMode', type: 'bool', label: 'Akismet Test Mode', default: false, order: 70),
				],
				pluginSlug: 'iikiti-spam-akismet',
				description: 'Akismet anti-spam API configuration for forms and comments.',
				storageAdapterKey: AkismetSettingsStorageAdapter::KEY,
			),
		];
	}
}
