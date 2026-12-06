<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\SpamAkismet\Spam\AkismetFormSpamLayer;

final class AkismetAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return AkismetFormSpamLayer::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create('Akismet Spam', '/spam/akismet', 'shield', 69, [], 'ROLE_SITE_MANAGER'),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/spam/akismet',
				title: 'Akismet Spam Protection',
				type: 'custom',
				component: 'AkismetSettings',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Configure encrypted Akismet API key, remote spam checking, and spam/ham feedback.',
				bundle: '/admin-plugins/iikiti-spam-akismet/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
