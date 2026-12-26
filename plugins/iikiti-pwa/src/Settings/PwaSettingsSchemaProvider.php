<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;
use iikiti\Extension\Pwa\Cache\CachingPresetCatalog;

final class PwaSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	public const string PLUGIN_SLUG = 'iikiti-pwa';
	public const string NAMESPACE = 'plugin.iikiti-pwa';

	public function getSettingsSchemas(): iterable
	{
		yield new SettingsSchema(
			namespace: self::NAMESPACE,
			label: 'PWA & Offline Mode',
			scopes: [SettingsScope::Site],
			sections: [
				new SettingsSection(key: 'manifest', label: 'Web App Manifest'),
				new SettingsSection(key: 'prompt', label: 'Install Prompt'),
				new SettingsSection(key: 'offline', label: 'Offline Fallback'),
				new SettingsSection(key: 'caching', label: 'Offline Caching'),
			],
			fields: [
				new SettingsField(key: 'enabled', type: 'bool', label: 'Enable PWA', section: 'manifest', default: false),
				new SettingsField(key: 'name', type: 'string', label: 'App Name', section: 'manifest', default: ''),
				new SettingsField(key: 'shortName', type: 'string', label: 'Short Name', section: 'manifest', default: ''),
				new SettingsField(key: 'description', type: 'string', label: 'Description', section: 'manifest', default: ''),
				new SettingsField(key: 'startUrl', type: 'string', label: 'Start URL', section: 'manifest', default: '/'),
				new SettingsField(key: 'display', type: 'select', label: 'Display Mode', section: 'manifest', default: 'standalone', options: [
					['value' => 'standalone', 'label' => 'Standalone'],
					['value' => 'minimal-ui', 'label' => 'Minimal UI'],
					['value' => 'browser', 'label' => 'Browser'],
					['value' => 'fullscreen', 'label' => 'Fullscreen'],
				]),
				new SettingsField(key: 'orientation', type: 'select', label: 'Orientation', section: 'manifest', default: 'any', options: [
					['value' => 'any', 'label' => 'Any'],
					['value' => 'portrait', 'label' => 'Portrait'],
					['value' => 'landscape', 'label' => 'Landscape'],
				]),
				new SettingsField(key: 'themeColor', type: 'string', label: 'Theme Color (#RRGGBB)', section: 'manifest', default: '#1e293b'),
				new SettingsField(key: 'backgroundColor', type: 'string', label: 'Background Color (#RRGGBB)', section: 'manifest', default: '#ffffff'),
				new SettingsField(key: 'icon192AssetId', type: 'media', label: 'Icon 192x192 (PNG/WebP)', section: 'manifest', default: ''),
				new SettingsField(key: 'icon512AssetId', type: 'media', label: 'Icon 512x512 (PNG/WebP)', section: 'manifest', default: ''),
				new SettingsField(key: 'iconMaskableAssetId', type: 'media', label: 'Maskable Icon 512x512 (PNG/WebP)', section: 'manifest', default: ''),

				new SettingsField(key: 'promptMode', type: 'select', label: 'Install Prompt Mode', section: 'prompt', default: 'manual', options: [
					['value' => 'manual', 'label' => 'Manual (JavaScript API Only)'],
					['value' => 'soft_banner', 'label' => 'Soft Banner'],
					['value' => 'floating_button', 'label' => 'Floating Install Button'],
				]),
				new SettingsField(key: 'promptDelaySeconds', type: 'int', label: 'Prompt Delay (Seconds)', section: 'prompt', default: 15, min: 0, max: 300),
				new SettingsField(key: 'promptTitle', type: 'string', label: 'Prompt Title', section: 'prompt', default: 'Install app'),
				new SettingsField(key: 'promptMessage', type: 'string', label: 'Prompt Message', section: 'prompt', default: 'Add this site to your home screen for quick access and offline reading.'),
				new SettingsField(key: 'iosInstructions', type: 'bool', label: 'Show iOS Safari Instructions', section: 'prompt', default: true),

				new SettingsField(key: 'offlineEnabled', type: 'bool', label: 'Enable Offline Caching & Fallback', section: 'offline', default: false),
				new SettingsField(key: 'requireFunctionalConsent', type: 'bool', label: 'Require Functional Consent', section: 'offline', default: true),
				new SettingsField(key: 'fallbackMode', type: 'select', label: 'Offline Fallback Source', section: 'offline', default: 'builtin', options: [
					['value' => 'builtin', 'label' => 'Built-in Branded Page'],
					['value' => 'page', 'label' => 'Published CMS Page'],
				]),
				new SettingsField(key: 'fallbackPageId', type: 'string', label: 'Fallback CMS Page ID', section: 'offline', default: ''),
				new SettingsField(key: 'offlineHeading', type: 'string', label: 'Offline Heading', section: 'offline', default: 'You are offline'),
				new SettingsField(key: 'offlineMessage', type: 'string', label: 'Offline Message', section: 'offline', default: 'Check your connection and try again. Previously visited pages may still be available.'),
				new SettingsField(key: 'offlineLogoAssetId', type: 'media', label: 'Offline Page Logo', section: 'offline', default: ''),

				new SettingsField(key: 'preset', type: 'select', label: 'Caching Preset', section: 'caching', default: CachingPresetCatalog::PRESET_STATIC_SITE, options: [
					['value' => CachingPresetCatalog::PRESET_OFF, 'label' => 'Off'],
					['value' => CachingPresetCatalog::PRESET_STATIC_SITE, 'label' => 'Static Site'],
					['value' => CachingPresetCatalog::PRESET_DOCS_PORTAL, 'label' => 'Docs Portal'],
					['value' => CachingPresetCatalog::PRESET_CUSTOM, 'label' => 'Custom Rules'],
				]),
				new SettingsField(key: 'precacheUrls', type: 'list', label: 'Precache URLs (max 50)', section: 'caching', default: []),
				new SettingsField(key: 'routeRules', type: 'json', label: 'Custom Route Rules (max 20)', section: 'caching', default: []),
				new SettingsField(key: 'navigationTimeoutMs', type: 'int', label: 'Navigation Timeout (ms)', section: 'caching', default: 4000, min: 1000, max: 10000),
				// Intentionally NOT readOnly so SettingsManager::save() can bump it (SettingsValidator restores readOnly fields).
				new SettingsField(key: 'cacheVersion', type: 'int', label: 'Cache Version', section: 'caching', default: 1, min: 1),
			],
			pluginSlug: self::PLUGIN_SLUG,
		);
	}
}
