<?php

declare(strict_types=1);

namespace iikiti\CMS\Admin;

use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;

/**
 * Dynamically contributes admin sidebar menu items and screens for every active
 * {@see ContentTypeDefinition} visible in the current site.
 */
final readonly class CustomContentAdminExtension implements AdminExtensionInterface
{
	public function __construct(
		private ContentTypeDefinitionRepository $contentTypes,
	) {
	}

	#[\Override]
	public function getMenuItems(): array
	{
		try {
			$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
			$items = [];
			$order = 29;
			foreach ($this->contentTypes->findAvailableForSite($siteId) as $ct) {
				$plural = $ct->getPluralLabel();
				$items[] = AdminMenuItem::create(
					'' !== $plural ? $plural : $ct->getLabel(),
					'/content/entries/'.$ct->getSlug(),
					'database',
					$order--,
					permission: 'CustomContentEntry:read',
				);
			}

			return $items;
		} catch (\Throwable) {
			return [];
		}
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		try {
			$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
			$screens = [];
			foreach ($this->contentTypes->findAvailableForSite($siteId) as $ct) {
				$slug = $ct->getSlug();
				$plural = $ct->getPluralLabel();
				$displayTitle = '' !== $plural ? $plural : $ct->getLabel();
				$screens[] = new AdminScreen(
					path: '/content/entries/'.$slug,
					title: $displayTitle,
					type: 'custom',
					apiPath: '/admin/content-entries/'.$slug,
					component: 'CustomContentEntries',
					description: sprintf('Manage %s entries', $displayTitle),
					config: ['typeSlug' => $slug],
					permission: 'CustomContentEntry:read',
				);
			}

			return $screens;
		} catch (\Throwable) {
			return [];
		}
	}
}
