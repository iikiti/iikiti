<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;

final class CommunicationsSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	public const string NAMESPACE = 'plugin.iikiti-communications';

	public function getSettingsSchemas(): iterable
	{
		yield new SettingsSchema(
			namespace: self::NAMESPACE,
			label: 'Communications',
			scopes: [SettingsScope::Site, SettingsScope::Application],
			sections: [
				new SettingsSection(key: 'identity', label: 'Sender Identity & Compliance'),
				new SettingsSection(key: 'tracking', label: 'Tracking & Retention'),
				new SettingsSection(key: 'senders', label: 'Sender Policies'),
				new SettingsSection(key: 'security', label: 'Transport Security'),
			],
			fields: [
				new SettingsField(key: 'fromName', type: 'string', label: 'Default From Name', section: 'identity', default: ''),
				new SettingsField(key: 'fromEmail', type: 'email', label: 'Default From Email', section: 'identity', default: ''),
				new SettingsField(key: 'replyTo', type: 'email', label: 'Default Reply-To', section: 'identity', default: ''),
				new SettingsField(key: 'postalAddress', type: 'textarea', label: 'Physical Postal Address (Required for Marketing)', section: 'identity', default: ''),
				new SettingsField(key: 'trackingStrategy', type: 'select', label: 'Tracking Strategy', section: 'tracking', default: 'none', options: [
					['value' => 'none', 'label' => 'None (Disabled)'],
					['value' => 'native', 'label' => 'Native (Signed Links & Consented Pixel)'],
				]),
				new SettingsField(key: 'retentionDays', type: 'integer', label: 'Delivery Log Retention (Days)', section: 'tracking', default: 90),
				new SettingsField(key: 'adminAlertRecipients', type: 'string', label: 'Admin Alert Recipients (comma-separated)', section: 'senders', default: ''),
				new SettingsField(key: 'senderPolicies', type: 'json', label: 'Per-Sender Policies', section: 'senders', default: []),
				new SettingsField(key: 'allowPrivateSmtpHosts', type: 'boolean', label: 'Allow Private/Loopback SMTP Hosts', section: 'security', default: false),
			],
		);
	}
}
