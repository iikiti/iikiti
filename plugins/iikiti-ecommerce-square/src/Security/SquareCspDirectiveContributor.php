<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Security;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommerceSquare\EcommerceSquareBundle;

final readonly class SquareCspDirectiveContributor implements CspDirectiveContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ?GatewayCredentialResolver $credentialResolver = null,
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
		$site = SiteRegistry::getCurrent();
		if (!$this->activationChecker->isActiveForSite(EcommerceSquareBundle::PLUGIN_SLUG, $site)) {
			return [];
		}

		$siteId = (int) ($site->getId() ?? 0);
		$creds = null !== $this->credentialResolver && $siteId > 0 ?
			$this->credentialResolver->resolveApiCredentials($siteId, 'square') :
			[];
		$isProduction = 'production' === ($creds['environment'] ?? ('prod' === $environment ? 'production' : 'sandbox'));

		if ($isProduction) {
			return [
				'script-src' => ['https://web.squarecdn.com'],
				'frame-src' => ['https://web.squarecdn.com'],
				'connect-src' => ['https://pci-connect.squareup.com', 'https://connect.squareup.com'],
			];
		}

		return [
			'script-src' => ['https://sandbox.web.squarecdn.com'],
			'frame-src' => ['https://sandbox.web.squarecdn.com'],
			'connect-src' => ['https://pci-connect.squareupsandbox.com', 'https://connect.squareupsandbox.com'],
		];
	}
}
