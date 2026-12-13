<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Security;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\EcommercePayPal\EcommercePayPalBundle;

final readonly class PayPalCspDirectiveContributor implements CspDirectiveContributorInterface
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
		if (!$this->activationChecker->isActiveForSite(EcommercePayPalBundle::PLUGIN_SLUG)) {
			return [];
		}

		return [
			'script-src' => ['https://www.paypal.com', 'https://www.sandbox.paypal.com'],
			'frame-src' => ['https://www.paypal.com', 'https://www.sandbox.paypal.com'],
			'connect-src' => ['https://api-m.paypal.com', 'https://api-m.sandbox.paypal.com'],
		];
	}
}
