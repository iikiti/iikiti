<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;

final class PrivacyDsarAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return PrivacyDsarBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Privacy DSAR & Retention',
				'/privacy/dsar',
				'shield-check',
				56,
				[],
				'ROLE_ADMIN',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/privacy/dsar',
				title: 'Privacy DSAR & Retention',
				type: 'custom',
				component: 'PrivacyDsarManager',
				permission: 'ROLE_ADMIN',
				description: 'Orchestrate GDPR Data Subject Access, Portability, and Erasure requests, automated retention policies, and personal data inventory.',
				bundle: '/admin-plugins/iikiti-privacy-dsar/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
