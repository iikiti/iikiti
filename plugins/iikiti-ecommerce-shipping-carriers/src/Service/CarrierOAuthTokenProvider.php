<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCredentials;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Caches OAuth2 client-credentials bearer tokens per (site, carrier, environment, credential fingerprint)
 * so checkout rate quotes avoid redundant token round-trips without ever storing raw secrets in cache keys.
 */
final readonly class CarrierOAuthTokenProvider
{
	public function __construct(
		private HttpClientInterface $httpClient,
		private CacheItemPoolInterface $cache,
	) {
	}

	public function getToken(
		int $siteId,
		string $carrierCode,
		string $tokenUrl,
		CarrierCredentials $credentials,
		string $clientIdKey = 'client_id',
		string $clientSecretKey = 'client_secret',
		?string $scope = null,
		bool $useBasicAuth = false,
	): string {
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('A valid siteId (> 0) is required for OAuth2 token caching.');
		}
		$clientId = $credentials->getString($clientIdKey);
		$clientSecret = $credentials->getString($clientSecretKey);
		if (null === $clientId || null === $clientSecret) {
			throw new \RuntimeException(sprintf('OAuth2 credentials (%s/%s) missing for carrier %s.', $clientIdKey, $clientSecretKey, $carrierCode));
		}

		$cacheKey = sprintf(
			'ecom_carrier_oauth_%d_%s_%s_%s',
			$siteId,
			preg_replace('/[^a-z0-9_]/i', '', $carrierCode),
			$credentials->environment,
			substr($credentials->fingerprint(), 0, 24),
		);

		$item = $this->cache->getItem($cacheKey);
		if ($item->isHit()) {
			$cached = $item->get();
			if (is_string($cached) && '' !== $cached) {
				return $cached;
			}
		}

		if (null === UriHelper::parseAbsoluteAuthorityUrl($tokenUrl, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe OAuth2 token URL.');
		}
		$body = ['grant_type' => 'client_credentials'];
		$headers = ['Accept' => 'application/json'];
		if ($useBasicAuth) {
			$headers['Authorization'] = 'Basic '.base64_encode($clientId.':'.$clientSecret);
		} else {
			$body['client_id'] = $clientId;
			$body['client_secret'] = $clientSecret;
		}
		if (null !== $scope && '' !== $scope) {
			$body['scope'] = $scope;
		}

		$response = $this->httpClient->request('POST', $tokenUrl, [
			'headers' => $headers,
			'body' => http_build_query($body),
			'max_redirects' => 0,
			'timeout' => 4.0,
		]);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400 || !is_string($data['access_token'] ?? null) || '' === $data['access_token']) {
			throw new \RuntimeException(sprintf('Failed to obtain OAuth2 token for carrier %s (HTTP %d).', $carrierCode, $status));
		}

		$token = $data['access_token'];
		$expiresIn = isset($data['expires_in']) ? max(60, (int) $data['expires_in'] - 60) : 300;
		$item->set($token);
		$item->expiresAfter($expiresIn);
		$this->cache->save($item);

		return $token;
	}
}
