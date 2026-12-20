<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCredentials;

/**
 * Resolves and stores per-site shipping carrier credentials and webhook signing
 * secrets exclusively in encrypted SecretsApi storage on the Site DbObject.
 */
final readonly class CarrierCredentialResolver
{
	public const SECRET_PREFIX = 'iikiti_ecommerce_carrier_credentials_';
	public const WEBHOOK_SECRET_PREFIX = 'iikiti_ecommerce_carrier_webhook_secret_';

	public function __construct(
		private ?SiteRepository $sites = null,
		private ?SecretsApi $secrets = null,
		private ?EntityManagerInterface $entityManager = null,
	) {
	}

	public function resolve(int $siteId, string $carrierCode, string $environment): CarrierCredentials
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return new CarrierCredentials($environment, []);
		}
		$stored = $this->secrets->get($site, self::secretKey($carrierCode));
		if (!is_array($stored)) {
			return new CarrierCredentials($environment, []);
		}

		return new CarrierCredentials($environment, $stored);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	public function store(int $siteId, string $carrierCode, array $credentials): bool
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return false;
		}
		$this->secrets->set($site, self::secretKey($carrierCode), $credentials);
		$this->entityManager?->flush();

		return true;
	}

	public function hasCredentials(int $siteId, string $carrierCode): bool
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return false;
		}
		$stored = $this->secrets->get($site, self::secretKey($carrierCode));

		return is_array($stored) && [] !== $stored;
	}

	/**
	 * @return list<string>
	 */
	public function resolveWebhookSecrets(Site $site, string $carrierCode): array
	{
		if (null === $this->secrets) {
			return [];
		}
		$raw = $this->secrets->get($site, self::webhookSecretKey($carrierCode));
		if (is_string($raw) && '' !== trim($raw)) {
			return [trim($raw)];
		}
		if (is_array($raw)) {
			$result = [];
			foreach ($raw as $item) {
				if (is_string($item) && '' !== trim($item)) {
					$result[] = trim($item);
				}
			}

			return $result;
		}

		return [];
	}

	/**
	 * @param string|list<string> $secrets
	 */
	public function storeWebhookSecrets(int $siteId, string $carrierCode, string|array $secrets): bool
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return false;
		}
		$this->secrets->set($site, self::webhookSecretKey($carrierCode), $secrets);
		$this->entityManager?->flush();

		return true;
	}

	public function loadSite(int $siteId): ?Site
	{
		if ($siteId <= 0 || null === $this->sites) {
			return null;
		}
		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);

		return $site instanceof Site ? $site : null;
	}

	public static function secretKey(string $carrierCode): string
	{
		return self::SECRET_PREFIX.strtolower((string) preg_replace('/[^a-z0-9_]/i', '', trim($carrierCode)));
	}

	public static function webhookSecretKey(string $carrierCode): string
	{
		return self::WEBHOOK_SECRET_PREFIX.strtolower((string) preg_replace('/[^a-z0-9_]/i', '', trim($carrierCode)));
	}
}
