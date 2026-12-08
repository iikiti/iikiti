<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;

final readonly class FormsSiteSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-forms',
				label: 'Forms Site Settings',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'spamThreshold', type: 'int', label: 'Spam Score Threshold', default: 50, min: 1, max: 500, section: 'spam', order: 10),
					new SettingsField(key: 'defaultPhrasesEnabled', type: 'bool', label: 'Enable Curated Common Spam Phrases', default: true, section: 'spam', order: 20),
					new SettingsField(key: 'knownSpammerCheckEnabled', type: 'bool', label: 'Match Known Spammer Emails & Phones', default: true, section: 'spam', order: 30),
					new SettingsField(key: 'linkCheckEnabled', type: 'bool', label: 'Flag Excessive Links', default: true, section: 'spam', order: 40),
					new SettingsField(key: 'maxLinks', type: 'int', label: 'Maximum Allowed Links', default: 3, min: 0, max: 50, section: 'spam', order: 50),
					new SettingsField(key: 'blockedKeywords', type: 'list', label: 'Blocked Keywords', default: [], section: 'spam', order: 60),
					new SettingsField(key: 'allowedKeywords', type: 'list', label: 'Allowed Keyword Exceptions', default: [], section: 'spam', order: 70),
					new SettingsField(key: 'defaultFromEmail', type: 'email', label: 'Default From Email', default: '', section: 'notifications', order: 10),
					new SettingsField(key: 'defaultFromName', type: 'string', label: 'Default From Name', default: '', section: 'notifications', order: 20),
				],
				pluginSlug: 'iikiti-forms',
				description: 'Site-wide form spam protection and notification defaults.',
				sections: [
					new SettingsSection('spam', 'Spam Protection', null, 10),
					new SettingsSection('notifications', 'Email Defaults', null, 20),
				],
				storageAdapterKey: FormSiteSettingsStorageAdapter::KEY,
			),
		];
	}
}
