<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class ConsentAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return 'consent-management';
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Privacy & Consent',
				'/privacy/consent-log',
				'shield-alert',
				55,
				[
					AdminMenuItem::create('Consent Log', '/privacy/consent-log', null, 0, [], 'ROLE_ADMIN'),
					AdminMenuItem::create('Banner & Legal Config', '/privacy/banner-config', null, 1, [], 'ROLE_ADMIN'),
					AdminMenuItem::create('Services & Vendors', '/privacy/services', null, 2, [], 'ROLE_ADMIN'),
					AdminMenuItem::create('Consent Groups', '/privacy/groups', null, 3, [], 'ROLE_ADMIN'),
					AdminMenuItem::create('Leak Auditor', '/privacy/leak-auditor', null, 4, [], 'ROLE_ADMIN'),
				],
				'ROLE_ADMIN',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/privacy/consent-log',
				title: 'Consent Log & Receipts',
				type: 'list',
				apiPath: '/api/admin/privacy/consent-log',
				permission: 'ROLE_ADMIN',
				icon: 'history',
				config: [
					'columns' => [
						['key' => 'proofToken', 'label' => 'Proof Token'],
						['key' => 'eventType', 'label' => 'Event'],
						['key' => 'legalFramework', 'label' => 'Framework'],
						['key' => 'geoCountry', 'label' => 'Country'],
						['key' => 'geoRegion', 'label' => 'Region'],
						['key' => 'createdAt', 'label' => 'Timestamp'],
					],
				],
			),
			new AdminScreen(
				path: '/privacy/banner-config',
				title: 'Banner & Legal Configuration',
				type: 'form',
				apiPath: '/api/admin/privacy/config',
				permission: 'ROLE_ADMIN',
				icon: 'settings',
				config: [
					'editPath' => '/privacy/banner-config',
					'fields' => [
						['key' => 'version', 'label' => 'Policy Version', 'type' => 'number', 'required' => true],
						['key' => 'blocking_mode', 'label' => 'Blocking Mode', 'type' => 'text', 'description' => 'strict, balanced, or audit_only'],
						['key' => 'consent_mode', 'label' => 'Google Consent Mode v2', 'type' => 'text', 'description' => 'basic (recommended) or advanced'],
						['key' => 'tcf_cmp_id', 'label' => 'IAB TCF CMP ID', 'type' => 'number', 'description' => 'Registered IAB Europe CMP ID (> 0 to enable tcfeuv2)'],
						['key' => 'framework_override', 'label' => 'Framework Override', 'type' => 'text', 'description' => 'Optional: gdpr, uk_gdpr, us_ca, us_nat, lgpd, ca_qc, etc.'],
						['key' => 'leak_monitor_enabled', 'label' => 'Enable Client Leak Monitor', 'type' => 'boolean'],
					],
				],
			),
			new AdminScreen(
				path: '/privacy/services',
				title: 'Services & Vendors',
				type: 'list',
				apiPath: '/api/admin/privacy/services',
				permission: 'ROLE_ADMIN',
				icon: 'layers',
				config: [
					'columns' => [
						['key' => 'serviceKey', 'label' => 'Key'],
						['key' => 'name', 'label' => 'Name'],
						['key' => 'category', 'label' => 'Category'],
						['key' => 'blockingMode', 'label' => 'Blocking'],
						['key' => 'enabled', 'label' => 'Enabled'],
					],
				],
			),
			new AdminScreen(
				path: '/privacy/groups',
				title: 'Multi-Site Consent Groups',
				type: 'list',
				apiPath: '/api/admin/privacy/consent-groups',
				permission: 'ROLE_ADMIN',
				icon: 'globe',
				config: [
					'columns' => [
						['key' => 'slug', 'label' => 'Slug'],
						['key' => 'name', 'label' => 'Name'],
						['key' => 'cookieDomain', 'label' => 'Cookie Domain'],
						['key' => 'policyVersion', 'label' => 'Policy Version'],
					],
				],
			),
			new AdminScreen(
				path: '/privacy/leak-auditor',
				title: 'Consent Leak Auditor',
				type: 'list',
				apiPath: '/api/admin/privacy/leak-audit/scans',
				permission: 'ROLE_ADMIN',
				icon: 'shield-check',
				config: [
					'columns' => [
						['key' => 'id', 'label' => 'Scan ID'],
						['key' => 'mode', 'label' => 'Mode'],
						['key' => 'status', 'label' => 'Status'],
						['key' => 'startedAt', 'label' => 'Started'],
					],
				],
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
