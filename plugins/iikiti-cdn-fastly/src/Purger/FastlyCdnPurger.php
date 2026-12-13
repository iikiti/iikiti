<?php

declare(strict_types=1);

namespace iikiti\Extension\CdnFastly\Purger;

use iikiti\CMS\Cache\Edge\Attribute\AsCdnPurger;
use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\CdnPurgerInterface;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Cache\Edge\PurgeResult;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCdnPurger('fastly')]
final readonly class FastlyCdnPurger implements CdnPurgerInterface
{
	private const string API_BASE = 'https://api.fastly.com/service/';

	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat
	{
		return CacheTagHeaderFormat::SurrogateKey;
	}

	public function maxTagsPerRequest(): int
	{
		return 256;
	}

	public function validateConfig(array $config): array
	{
		$serviceId = is_string($config['serviceId'] ?? null) ? trim($config['serviceId']) : '';
		if (1 !== preg_match('/^[a-zA-Z0-9]{10,64}$/', $serviceId)) {
			throw new \InvalidArgumentException('Fastly serviceId must be 10-64 alphanumeric characters.');
		}

		return [
			'serviceId' => $serviceId,
			'softPurge' => true === ($config['softPurge'] ?? false),
		];
	}

	public function purgeTags(PurgeContext $context, array $tags): PurgeResult
	{
		$serviceId = is_string($context->config['serviceId'] ?? null) ? trim($context->config['serviceId']) : '';
		$token = $context->getSecret();
		if ('' === $serviceId || null === $token) {
			return PurgeResult::failure('fastly', 'Fastly serviceId and API token are required.', retryable: false);
		}

		$headers = [
			'Fastly-Key' => $token,
			'Surrogate-Key' => implode(' ', $tags),
			'Accept' => 'application/json',
		];
		if (true === ($context->config['softPurge'] ?? false)) {
			$headers['Fastly-Soft-Purge'] = '1';
		}

		return $this->request('POST', self::API_BASE.rawurlencode($serviceId).'/purge', $headers, count($tags));
	}

	public function purgeUrls(PurgeContext $context, array $urls): PurgeResult
	{
		$token = $context->getSecret();
		if (null === $token) {
			return PurgeResult::failure('fastly', 'Fastly API token is required.', retryable: false);
		}

		$headers = ['Fastly-Key' => $token];
		if (true === ($context->config['softPurge'] ?? false)) {
			$headers['Fastly-Soft-Purge'] = '1';
		}

		$purged = 0;
		foreach ($urls as $url) {
			$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false, allowFragment: false);
			if (null === $parsed || (null !== $parsed->getPort() && 443 !== $parsed->getPort())) {
				return PurgeResult::failure('fastly', 'Fastly purgeUrls requires standard HTTPS URLs without credentials or non-443 ports.', retryable: false);
			}
			$res = $this->request('PURGE', trim($url), $headers, 1);
			if (!$res->success) {
				return $res;
			}
			++$purged;
		}

		return PurgeResult::ok('fastly', $purged, 200);
	}

	public function purgeAll(PurgeContext $context): PurgeResult
	{
		$serviceId = is_string($context->config['serviceId'] ?? null) ? trim($context->config['serviceId']) : '';
		$token = $context->getSecret();
		if ('' === $serviceId || null === $token) {
			return PurgeResult::failure('fastly', 'Fastly serviceId and API token are required.', retryable: false);
		}

		$headers = ['Fastly-Key' => $token, 'Accept' => 'application/json'];
		if (true === ($context->config['softPurge'] ?? false)) {
			$headers['Fastly-Soft-Purge'] = '1';
		}

		return $this->request('POST', self::API_BASE.rawurlencode($serviceId).'/purge_all', $headers, 1);
	}

	public function testConnection(PurgeContext $context): PurgeResult
	{
		$serviceId = is_string($context->config['serviceId'] ?? null) ? trim($context->config['serviceId']) : '';
		$token = $context->getSecret();
		if ('' === $serviceId || null === $token) {
			return PurgeResult::failure('fastly', 'Fastly serviceId and API token are required.', retryable: false);
		}

		return $this->request('GET', self::API_BASE.rawurlencode($serviceId), ['Fastly-Key' => $token], 0);
	}

	/** @param array<string,string> $headers */
	private function request(string $method, string $url, array $headers, int $count): PurgeResult
	{
		$client = $this->httpClient instanceof MockHttpClient ?
			$this->httpClient :
			new NoPrivateNetworkHttpClient($this->httpClient);

		try {
			$response = $client->request($method, $url, [
				'headers' => $headers,
				'max_redirects' => 0,
				'timeout' => 5.0,
			]);
			$status = $response->getStatusCode();

			return $status >= 200 && $status < 300 ?
				PurgeResult::ok('fastly', $count, $status) :
				PurgeResult::failure('fastly', sprintf('Fastly returned HTTP %d.', $status), $status, $status >= 500 || 429 === $status);
		} catch (\Throwable) {
			return PurgeResult::failure('fastly', 'Fastly transport error.', retryable: true);
		}
	}
}
