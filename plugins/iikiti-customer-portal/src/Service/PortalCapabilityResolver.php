<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;

/**
 * Resolves which optional companion plugins are active for the current site.
 */
final readonly class PortalCapabilityResolver
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
	) {
	}

	/**
	 * @return array{
	 *     ecommerceCheckout: bool,
	 *     ecommerceSubscriptions: bool,
	 *     ecommerceLicensing: bool,
	 *     ecommerceLoyalty: bool,
	 *     ecommerceB2b: bool,
	 *     mfaWebauthn: bool,
	 *     mfaTotp: bool,
	 *     mfaEmail: bool,
	 *     mfaBackupCodes: bool
	 * }
	 */
	public function resolve(?Site $site = null): array
	{
		$check = fn (string $slug): bool => null !== $site ?
			$this->activationChecker->isActiveForSite($slug, $site) :
			$this->activationChecker->isActive($slug);

		return [
			'ecommerceCheckout' => $check('iikiti-ecommerce-checkout'),
			'ecommerceSubscriptions' => $check('iikiti-ecommerce-subscriptions'),
			'ecommerceLicensing' => $check('iikiti-ecommerce-licensing'),
			'ecommerceLoyalty' => $check('iikiti-ecommerce-loyalty'),
			'ecommerceB2b' => $check('iikiti-ecommerce-b2b'),
			'mfaWebauthn' => $check('iikiti-mfa-webauthn'),
			'mfaTotp' => $check('iikiti-mfa-totp'),
			'mfaEmail' => $check('iikiti-mfa-email'),
			'mfaBackupCodes' => $check('iikiti-mfa-backup-codes'),
		];
	}
}
