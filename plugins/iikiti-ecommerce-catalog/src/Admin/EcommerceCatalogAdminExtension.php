<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Admin;

use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\Extension\EcommerceCatalog\EcommerceCatalogBundle;

final class EcommerceCatalogAdminExtension implements PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceCatalogBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [];
	}
}
