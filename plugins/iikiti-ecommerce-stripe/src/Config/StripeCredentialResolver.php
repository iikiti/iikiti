<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Config;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;

/**
 * Resolves per-site Stripe API secret keys from encrypted SecretsApi storage
 * on the Site entity, with an optional STRIPE_SECRET_KEY environment fallback.
 */
final readonly class StripeCredentialResolver
{
	public const SECRET_PROPERTY = 'iikiti_ecommerce_stripe_credentials';

	public function __construct(
		private ?SiteRepository $sites = null,
		private ?SecretsApi $secrets = null,
		private string $envSecretKey = '',
		private string $envPublishableKey = '',
	) {
	}

	public function resolveSecretKey(int $siteId): ?string
	{
		if ($siteId > 0 && null !== $this->sites && null !== $this->secrets) {
			$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($site instanceof Site) {
				$stored = $this->secrets->get($site, self::SECRET_PROPERTY);
				if (is_array($stored) && is_string($stored['secret_key'] ?? null) && '' !== trim($stored['secret_key'])) {
					return trim($stored['secret_key']);
				}
				if (is_string($stored) && '' !== trim($stored)) {
					return trim($stored);
				}
			}
		}

		$fallback = trim($this->envSecretKey);

		return '' !== $fallback ? $fallback : null;
	}

	public function resolvePublishableKey(int $siteId): ?string
	{
		if ($siteId > 0 && null !== $this->sites && null !== $this->secrets) {
			$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($site instanceof Site) {
				$stored = $this->secrets->get($site, self::SECRET_PROPERTY);
				if (is_array($stored) && is_string($stored['publishable_key'] ?? null) && '' !== trim($stored['publishable_key'])) {
					return trim($stored['publishable_key']);
				}
			}
		}

		$fallback = trim($this->envPublishableKey);
		if ('' !== $fallback) {
			return $fallback;
		}
		$env = getenv('STRIPE_PUBLISHABLE_KEY');

		return is_string($env) && '' !== trim($env) ? trim($env) : null;
	}
}
