<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Webhooks\EventSubscriber\WebhookDomainEventSubscriber;

final class WebhooksAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return WebhookDomainEventSubscriber::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Webhooks',
				'/webhooks',
				'webhook',
				69,
				[],
				'ROLE_SITE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/webhooks',
				title: 'Webhooks',
				type: 'custom',
				component: 'WebhooksManager',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Manage signed outbound webhook subscriptions, delivery history, and dead-letter replays.',
				bundle: '/admin-plugins/iikiti-webhooks/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
