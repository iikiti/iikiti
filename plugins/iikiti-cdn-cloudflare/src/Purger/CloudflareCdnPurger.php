<?php

declare(strict_types=1);

namespace iikiti\Extension\CdnCloudflare\Purger;

use iikiti\CMS\Cache\Edge\Attribute\AsCdnPurger;
use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\CdnPurgerInterface;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Cache\Edge\PurgeResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCdnPurger('cloudflare')]
final readonly class CloudflareCdnPurger implements CdnPurgerInterface
{
	private const string API_BASE = 'https://api.cloudflare.com/client/v4/zones/';

	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat
	{
		return CacheTagHeaderFormat::CacheTag;
	}

	public function maxTagsPerRequest(): int
	{
		return 30;
	}

	public function validateConfig(array $config): array
	{
		$zoneId = is_string($config['zoneId'] ?? null) ? trim($config['zoneId']) : '';
		if (1 !== preg_match('/^[a-f0-9]{32}$/i', $zoneId)) {
			throw new \InvalidArgumentException('Cloudflare zoneId must be a 32-character hexadecimal string.');
		}

		return ['zoneId' => strtolower($zoneId)];
	}

	public function purgeTags(PurgeContext $context, array $tags): PurgeResult
	{
		return $this->postPurge($context, ['tags' => $tags], count($tags));
	}

	public function purgeUrls(PurgeContext $context, array $urls): PurgeResult
	{
		return $this->postPurge($context, ['files' => $urls], count($urls));
	}

	public function purgeAll(PurgeContext $context): PurgeResult
	{
		return $this->postPurge($context, ['purge_everything' => true], 1);
	}

	public function testConnection(PurgeContext $context): PurgeResult
	{
		$zoneId = is_string($context->config['zoneId'] ?? null) ? trim($context->config['zoneId']) : '';
		$token = $context->getSecret();
		if ('' === $zoneId || null === $token) {
			return PurgeResult::failure('cloudflare', 'Cloudflare zoneId and API token are required.', retryable: false);
		}

		try {
			$response = $this->httpClient->request('GET', self::API_BASE.rawurlencode($zoneId), [
				'headers' => ['Authorization' => 'Bearer '.$token],
				'max_redirects' => 0,
				'timeout' => 5.0,
			]);
			$status = $response->getStatusCode();

			return $status >= 200 && $status < 300 ?
				PurgeResult::ok('cloudflare', 0, $status) :
				PurgeResult::failure('cloudflare', sprintf('Cloudflare returned HTTP %d.', $status), $status, $status >= 500 || 429 === $status);
		} catch (\Throwable) {
			return PurgeResult::failure('cloudflare', 'Cloudflare transport error.', retryable: true);
		}
	}

	/** @param array<string,mixed> $body */
	private function postPurge(PurgeContext $context, array $body, int $count): PurgeResult
	{
		$zoneId = is_string($context->config['zoneId'] ?? null) ? trim($context->config['zoneId']) : '';
		$token = $context->getSecret();
		if ('' === $zoneId || null === $token) {
			return PurgeResult::failure('cloudflare', 'Cloudflare zoneId and API token are required.', retryable: false);
		}

		try {
			$response = $this->httpClient->request('POST', self::API_BASE.rawurlencode($zoneId).'/purge_cache', [
				'headers' => [
					'Authorization' => 'Bearer '.$token,
					'Content-Type' => 'application/json',
				],
				'json' => $body,
				'max_redirects' => 0,
				'timeout' => 5.0,
			]);
			$status = $response->getStatusCode();

			return $status >= 200 && $status < 300 ?
				PurgeResult::ok('cloudflare', $count, $status) :
				PurgeResult::failure('cloudflare', sprintf('Cloudflare purge returned HTTP %d.', $status), $status, $status >= 500 || 429 === $status);
		} catch (\Throwable) {
			return PurgeResult::failure('cloudflare', 'Cloudflare transport error.', retryable: true);
		}
	}
}
