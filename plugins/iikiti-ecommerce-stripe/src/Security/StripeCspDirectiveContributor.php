<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Security;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\EcommerceStripe\EcommerceStripeBundle;

/**
 * Contributes exact Stripe CSP origins ONLY when iikiti-ecommerce-stripe is active
 * for the current SiteRegistry site (fails closed when no site context exists).
 */
final readonly class StripeCspDirectiveContributor implements CspDirectiveContributorInterface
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

		if (!$this->activationChecker->isActiveForSite(EcommerceStripeBundle::PLUGIN_SLUG)) {
			return [];
		}

		return [
			'script-src' => ['https://js.stripe.com'],
			'frame-src' => ['https://js.stripe.com', 'https://hooks.stripe.com'],
			'connect-src' => ['https://api.stripe.com'],
		];
	}
}
