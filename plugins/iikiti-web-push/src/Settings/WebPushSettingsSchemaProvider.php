<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;

final class WebPushSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	public const string NAMESPACE = 'plugin.iikiti-web-push';

	public function getSettingsSchemas(): iterable
	{
		yield new SettingsSchema(
			namespace: self::NAMESPACE,
			label: 'Web Push Notifications',
			scopes: [SettingsScope::Site],
			sections: [
				new SettingsSection(key: 'general', label: 'General'),
				new SettingsSection(key: 'prompt', label: 'Subscription Prompt'),
				new SettingsSection(key: 'retention', label: 'Retention & Cleanup'),
			],
			fields: [
				new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Web Push Notifications', section: 'general', default: false),
				new SettingsField(key: 'vapidSubject', type: 'string', label: 'VAPID Subject (mailto: or https://)', section: 'general', default: ''),
				new SettingsField(key: 'defaultIconUrl', type: 'string', label: 'Default Notification Icon URL', section: 'general', default: ''),
				new SettingsField(key: 'defaultBadgeUrl', type: 'string', label: 'Default Notification Badge URL', section: 'general', default: ''),
				new SettingsField(key: 'promptMode', type: 'select', label: 'Prompt Mode', section: 'prompt', default: 'manual', options: [
					['value' => 'manual', 'label' => 'Manual (JavaScript API Only)'],
					['value' => 'soft_banner', 'label' => 'Soft Banner'],
					['value' => 'floating_bell', 'label' => 'Floating Bell Button'],
				]),
				new SettingsField(key: 'promptDelaySeconds', type: 'int', label: 'Prompt Delay (Seconds)', section: 'prompt', default: 15, min: 0, max: 300),
				new SettingsField(key: 'promptTitle', type: 'string', label: 'Prompt Title', section: 'prompt', default: 'Stay updated'),
				new SettingsField(key: 'promptMessage', type: 'string', label: 'Prompt Message', section: 'prompt', default: 'Get notified about new updates and alerts.'),
				new SettingsField(key: 'retentionDays', type: 'int', label: 'Delivery Log Retention (Days)', section: 'retention', default: 90, min: 1, max: 3650),
			],
			pluginSlug: 'iikiti-web-push',
		);
	}
}
