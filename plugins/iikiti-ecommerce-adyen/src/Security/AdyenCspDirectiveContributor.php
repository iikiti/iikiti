<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Security;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\EcommerceAdyen\EcommerceAdyenBundle;

final readonly class AdyenCspDirectiveContributor implements CspDirectiveContributorInterface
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
		if (!$this->activationChecker->isActiveForSite(EcommerceAdyenBundle::PLUGIN_SLUG)) {
			return [];
		}

		return [
			'script-src' => ['https://checkoutshopper-live.adyen.com', 'https://checkoutshopper-test.adyen.com'],
			'style-src' => ['https://checkoutshopper-live.adyen.com', 'https://checkoutshopper-test.adyen.com'],
			'frame-src' => ['https://checkoutshopper-live.adyen.com', 'https://checkoutshopper-test.adyen.com'],
			'connect-src' => ['https://checkoutshopper-live.adyen.com', 'https://checkoutshopper-test.adyen.com'],
		];
	}
}
