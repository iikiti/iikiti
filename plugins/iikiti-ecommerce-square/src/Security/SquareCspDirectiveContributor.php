<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Security;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\EcommerceSquare\EcommerceSquareBundle;

final readonly class SquareCspDirectiveContributor implements CspDirectiveContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
	) {
	}

	/**
	 * @return array<string, list<string>>
	 */
	#[\Override]
	public function getDirectives(string $environment): array
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return [];
		}
		if (!$this->activationChecker->isActiveForSite(EcommerceSquareBundle::PLUGIN_SLUG)) {
			return [];
		}

		return [
			'script-src' => ['https://web.squarecdn.com', 'https://sandbox.web.squarecdn.com'],
			'frame-src' => ['https://web.squarecdn.com', 'https://sandbox.web.squarecdn.com'],
			'connect-src' => ['https://pci-connect.squareup.com', 'https://connect.squareup.com'],
		];
	}
}
