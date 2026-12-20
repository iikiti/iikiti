<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\EcommerceTaxProviders\Contract\TaxProviderCredentials;

/**
 * Resolves and persists per-site tax provider credentials exclusively via
 * encrypted SecretsApi storage on the Site DbObject.
 */
final readonly class TaxProviderCredentialResolver
{
	public const SECRET_PREFIX = 'iikiti_ecommerce_tax_provider_credentials_';

	public function __construct(
		private ?SiteRepository $sites = null,
		private ?SecretsApi $secrets = null,
		private ?EntityManagerInterface $entityManager = null,
	) {
	}

	public function resolve(int $siteId, string $providerCode, string $environment): TaxProviderCredentials
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return new TaxProviderCredentials($environment, []);
		}

		$stored = $this->secrets->get($site, self::secretKey($providerCode));
		if (!is_array($stored)) {
			return new TaxProviderCredentials($environment, []);
		}

		return new TaxProviderCredentials($environment, $stored);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	public function store(int $siteId, string $providerCode, array $credentials): bool
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return false;
		}
		$this->secrets->set($site, self::secretKey($providerCode), $credentials);
		$this->entityManager?->flush();

		return true;
	}

	public function hasCredentials(int $siteId, string $providerCode): bool
	{
		$site = $this->loadSite($siteId);
		if (null === $site || null === $this->secrets) {
			return false;
		}
		$stored = $this->secrets->get($site, self::secretKey($providerCode));

		return is_array($stored) && [] !== $stored;
	}

	public function loadSite(int $siteId): ?Site
	{
		if ($siteId <= 0 || null === $this->sites) {
			return null;
		}
		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);

		return $site instanceof Site ? $site : null;
	}

	public static function secretKey(string $providerCode): string
	{
		return self::SECRET_PREFIX.strtolower((string) preg_replace('/[^a-z0-9_]/i', '', trim($providerCode)));
	}
}
