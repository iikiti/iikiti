<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Security;

use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\Directory\Map\DirectoryMapProviderRegistry;

/**
 * Contributes external tile origins of registered directory map providers to `img-src`.
 */
final readonly class DirectoryCspDirectiveContributor implements CspDirectiveContributorInterface
{
	public function __construct(
		private DirectoryMapProviderRegistry $mapProviders,
	) {
	}

	public function getDirectives(string $environment): array
	{
		$origins = [];
		foreach ($this->mapProviders->listDescriptors() as $desc) {
			foreach ($desc['externalOrigins'] as $origin) {
				if (str_starts_with($origin, 'https://')) {
					$origins[$origin] = $origin;
				}
			}
		}

		if ([] === $origins) {
			return [];
		}

		return [
			'img-src' => array_values($origins),
		];
	}
}
