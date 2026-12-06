<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

/**
 * Registers iikiti's built-in navigation menu locations.
 */
final readonly class CoreMenuLocationProvider implements MenuLocationProviderInterface
{
	#[\Override]
	public function getMenuLocations(): array
	{
		return [
			new MenuLocation('primary', 'Primary Navigation', 'Main site header navigation'),
			new MenuLocation('footer', 'Footer Navigation', 'Site footer links'),
			new MenuLocation('sidebar', 'Sidebar Navigation', 'Secondary or section sidebar navigation'),
			new MenuLocation('utility', 'Utility Bar', 'Top utility or account links'),
		];
	}
}
