<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point allowing core and theme/feature plugins to advertise named
 * navigation menu locations.
 */
#[AutoconfigureTag('iikiti.cms.menu_location_provider')]
interface MenuLocationProviderInterface
{
	/** @return list<MenuLocation> */
	public function getMenuLocations(): array;
}
