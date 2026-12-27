<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class TranslationAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-translation';
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Translations',
				'/translations',
				'languages',
				68,
				[],
				'ROLE_EDITOR',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/translations',
				title: 'Translations',
				type: 'custom',
				component: 'TranslationManager',
				permission: 'ROLE_EDITOR',
				description: 'Locale coverage and drift dashboard, Translation Memory & Glossary, XLIFF 2.1/JSON exchange, AI draft translation, and TMS/MT connectors.',
				bundle: '/admin-plugins/iikiti-translation/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
