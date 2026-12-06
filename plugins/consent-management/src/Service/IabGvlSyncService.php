<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use iikiti\CMS\Url\UriHelper;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches and caches the official IAB Global Vendor List (GVL v3) locally
 * on the server so visitor browsers never connect to vendorlist.consensu.org.
 */
final readonly class IabGvlSyncService
{
	public const DEFAULT_GVL_URL = 'https://vendor-list.consensu.org/v3/vendor-list.json';
	private const CACHE_KEY = 'iikiti_consent_iab_gvl_v3';

	public function __construct(
		private HttpClientInterface $httpClient,
		private CacheItemPoolInterface $cache,
	) {
	}

	/**
	 * @return array{vendorListVersion:int,lastUpdated:string,vendorCount:int}
	 */
	public function sync(string $url = self::DEFAULT_GVL_URL): array
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false);
		if (null === $parsed || 'vendor-list.consensu.org' !== strtolower((string) $parsed->getAsciiHost())) {
			throw new \InvalidArgumentException('GVL URL must be an HTTPS URL on vendor-list.consensu.org.');
		}

		$response = $this->httpClient->request('GET', $parsed->toAsciiString(), [
			'timeout' => 15,
			'max_redirects' => 0,
			'headers' => ['User-Agent' => 'iikiti-cmp/2.0'],
		]);
		$decoded = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($decoded) || !isset($decoded['vendorListVersion'], $decoded['vendors']) || !is_array($decoded['vendors'])) {
			throw new \RuntimeException('Invalid IAB Global Vendor List payload.');
		}

		$item = $this->cache->getItem(self::CACHE_KEY);
		$item->set($decoded);
		$item->expiresAfter(604800); // 7 days
		$this->cache->save($item);

		return [
			'vendorListVersion' => (int) $decoded['vendorListVersion'],
			'lastUpdated' => is_string($decoded['lastUpdated'] ?? null) ? $decoded['lastUpdated'] : '',
			'vendorCount' => count($decoded['vendors']),
		];
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getCachedGvl(): ?array
	{
		$item = $this->cache->getItem(self::CACHE_KEY);
		if (!$item->isHit()) {
			return null;
		}
		$val = $item->get();

		return is_array($val) ? $val : null;
	}
}
