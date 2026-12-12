<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;

final readonly class CoreSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'core.application.editing_mode',
				label: 'Application Editing Mode',
				scopes: [SettingsScope::Application],
				fields: [
					new SettingsField(
						key: 'editor_editing_mode',
						type: 'select',
						label: 'Default Editing Mode',
						description: 'Default multi-user editing mode across all sites.',
						default: 'collaborative',
						options: [
							['value' => 'collaborative', 'label' => 'Real-Time Collaborative'],
							['value' => 'exclusive', 'label' => 'Single-User Exclusive Lock'],
						],
					),
				],
				description: 'Application-wide default editing mode for pages, templates, forms, and settings.',
				requiredRoles: ['ROLE_ADMIN', 'ROLE_SYSTEM'],
			),
			new SettingsSchema(
				namespace: 'core.site.editing_mode',
				label: 'Site Editing Mode',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(
						key: 'editor_editing_mode',
						type: 'select',
						label: 'Site Editing Mode Override',
						description: 'Inherit from application default or override for this site.',
						default: 'inherit',
						options: [
							['value' => 'inherit', 'label' => 'Inherit from Application'],
							['value' => 'collaborative', 'label' => 'Real-Time Collaborative'],
							['value' => 'exclusive', 'label' => 'Single-User Exclusive Lock'],
						],
					),
				],
				description: 'Site-level editing mode override.',
			),
			new SettingsSchema(
				namespace: 'core.site.intranet',
				label: 'Site Intranet & Access',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Intranet Mode', default: false, order: 10),
					new SettingsField(key: 'loginPath', type: 'string', label: 'Login Path', default: '/login', order: 20),
					new SettingsField(key: 'allowPublicAssets', type: 'bool', label: 'Allow Public Assets', default: false, order: 30),
				],
				description: 'Site-wide intranet authentication requirements.',
				configKey: 'intranet',
			),
			new SettingsSchema(
				namespace: 'core.site.edge_cache',
				label: 'Site Edge Caching',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable Edge Caching', default: false, order: 10),
					new SettingsField(key: 'defaultTtl', type: 'int', label: 'Default TTL (seconds)', default: 300, min: 0, max: 31536000, order: 20),
					new SettingsField(key: 'staleWhileRevalidate', type: 'int', label: 'Stale-While-Revalidate (seconds)', default: 60, min: 0, max: 86400, order: 30),
				],
				description: 'HTTP edge caching policy for public pages.',
				configKey: 'edge_cache',
			),
			new SettingsSchema(
				namespace: 'core.site.delivery',
				label: 'Site Delivery API',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'anonymousAccess', type: 'bool', label: 'Allow Anonymous Delivery API Access', default: false, order: 10),
				],
				description: 'Headless Delivery API access policy.',
				configKey: 'delivery',
			),
			new SettingsSchema(
				namespace: 'core.application.content_types',
				label: 'Content Type Schema Evolution',
				scopes: [SettingsScope::Application],
				fields: [
					new SettingsField(
						key: 'schema_backup_retention_days',
						type: 'int',
						label: 'Schema Backup Retention (days)',
						description: 'Number of days to retain staged backup values for completed schema migrations before pruning.',
						default: 30,
						min: 1,
						max: 3650,
						order: 10,
					),
					new SettingsField(
						key: 'deprecation_grace_period_days',
						type: 'int',
						label: 'Deprecation Grace Period (days)',
						description: 'Minimum days a field must remain deprecated before it can be dropped (0 disables time-based grace period).',
						default: 7,
						min: 0,
						max: 365,
						order: 20,
					),
				],
				description: 'Application-wide guardrails for Custom Content Type schema evolution.',
				requiredRoles: ['ROLE_ADMIN', 'ROLE_SYSTEM'],
			),
			new SettingsSchema(
				namespace: 'core.user.preferences',
				label: 'User Preferences',
				scopes: [SettingsScope::User],
				fields: [
					new SettingsField(key: 'timezone', type: 'string', label: 'Timezone', default: 'UTC', section: 'localization', order: 10),
					new SettingsField(key: 'preferred_locale', type: 'string', label: 'Preferred Locale', default: 'en-US', section: 'localization', order: 20),
					new SettingsField(key: 'theme', type: 'select', label: 'Admin Theme', default: 'system', options: [
						['value' => 'system', 'label' => 'System Default'],
						['value' => 'light', 'label' => 'Light'],
						['value' => 'dark', 'label' => 'Dark'],
					], section: 'appearance', order: 30),
				],
				description: 'Personal localization and admin interface preferences.',
				requiredRoles: ['ROLE_USER'],
				sections: [
					new SettingsSection('localization', 'Localization', 'Timezone and language preferences', 10),
					new SettingsSection('appearance', 'Appearance', 'Interface theme preferences', 20),
				],
			),
		];
	}
}
