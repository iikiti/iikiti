<?php

declare(strict_types=1);

namespace iikiti\Extension\CdnVarnish\Purger;

use iikiti\CMS\Cache\Edge\Attribute\AsCdnPurger;
use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\CdnPurgerInterface;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Cache\Edge\PurgeResult;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Varnish xkey purger. Endpoints are read strictly from IIKITI_VARNISH_PURGE_ENDPOINTS
 * (never from admin-supplied config) to prevent internal network SSRF.
 */
#[AsCdnPurger('varnish')]
final readonly class VarnishCdnPurger implements CdnPurgerInterface
{
	private const string DEFAULT_SECRET_HEADER = 'X-Varnish-Purge-Secret';

	/** @var list<string> */
	private array $endpoints;
	private CacheTag $cacheTag;

	public function __construct(
		private HttpClientInterface $httpClient,
		#[Autowire('%iikiti_varnish_purge_endpoints%')]
		string $endpointsCsv = '',
		?CacheTag $cacheTag = null,
	) {
		$this->endpoints = array_values(array_filter(
			array_map('trim', explode(',', $endpointsCsv)),
			static fn (string $url): bool => '' !== $url,
		));
		$this->cacheTag = $cacheTag ?? new CacheTag('');
	}

	public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat
	{
		return CacheTagHeaderFormat::Xkey;
	}

	public function maxTagsPerRequest(): int
	{
		return 100;
	}

	public function validateConfig(array $config): array
	{
		$secretHeader = is_string($config['secretHeaderName'] ?? null) ? trim($config['secretHeaderName']) : self::DEFAULT_SECRET_HEADER;
		if ('' === $secretHeader || strlen($secretHeader) > 64 || 1 !== preg_match('/^[a-zA-Z0-9-]+$/', $secretHeader)) {
			throw new \InvalidArgumentException('Invalid Varnish secretHeaderName.');
		}

		return [
			'softPurge' => true === ($config['softPurge'] ?? false),
			'secretHeaderName' => $secretHeader,
		];
	}

	public function purgeTags(PurgeContext $context, array $tags): PurgeResult
	{
		if ([] === $this->endpoints) {
			return PurgeResult::failure('varnish', 'No Varnish purge endpoints configured (IIKITI_VARNISH_PURGE_ENDPOINTS).', retryable: false);
		}

		$purgeHeader = true === ($context->config['softPurge'] ?? false) ? 'xkey-softpurge' : 'xkey-purge';
		$headers = $this->baseHeaders($context);
		$headers[$purgeHeader] = implode(' ', $tags);

		return $this->fanOut('PURGE', $headers, count($tags));
	}

	public function purgeUrls(PurgeContext $context, array $urls): PurgeResult
	{
		if ([] === $this->endpoints) {
			return PurgeResult::failure('varnish', 'No Varnish purge endpoints configured (IIKITI_VARNISH_PURGE_ENDPOINTS).', retryable: false);
		}

		$headers = $this->baseHeaders($context);
		$purged = 0;
		foreach ($urls as $url) {
			$parsedPath = UriHelper::extractPath($url);
			$path = is_string($parsedPath) && '' !== $parsedPath ? $parsedPath : '/';
			$res = $this->fanOut('PURGE', $headers, 1, $path);
			if (!$res->success) {
				return $res;
			}
			++$purged;
		}

		return PurgeResult::ok('varnish', $purged, 200);
	}

	public function purgeAll(PurgeContext $context): PurgeResult
	{
		$siteId = $context->site->getId();
		if (null === $siteId) {
			return PurgeResult::failure('varnish', 'Site ID is required for Varnish purgeAll.', retryable: false);
		}

		return $this->purgeTags($context, [$this->cacheTag->site($siteId)]);
	}

	public function testConnection(PurgeContext $context): PurgeResult
	{
		if ([] === $this->endpoints) {
			return PurgeResult::failure('varnish', 'No Varnish purge endpoints configured (IIKITI_VARNISH_PURGE_ENDPOINTS).', retryable: false);
		}

		return $this->fanOut('HEAD', $this->baseHeaders($context), 0);
	}

	/** @return array<string,string> */
	private function baseHeaders(PurgeContext $context): array
	{
		$headers = [];
		$secret = $context->getSecret();
		if (null !== $secret) {
			$headerName = is_string($context->config['secretHeaderName'] ?? null) && '' !== trim($context->config['secretHeaderName']) ?
				trim($context->config['secretHeaderName']) :
				self::DEFAULT_SECRET_HEADER;
			$headers[$headerName] = $secret;
		}

		return $headers;
	}

	/** @param array<string,string> $headers */
	private function fanOut(string $method, array $headers, int $count, string $path = '/'): PurgeResult
	{
		foreach ($this->endpoints as $endpoint) {
			$url = rtrim($endpoint, '/').'/'.ltrim($path, '/');
			try {
				$response = $this->httpClient->request($method, $url, [
					'headers' => $headers,
					'max_redirects' => 0,
					'timeout' => 5.0,
				]);
				$status = $response->getStatusCode();
				if ($status < 200 || $status >= 300) {
					return PurgeResult::failure('varnish', sprintf('Varnish endpoint returned HTTP %d.', $status), $status, $status >= 500);
				}
			} catch (\Throwable) {
				return PurgeResult::failure('varnish', 'Varnish transport error.', retryable: true);
			}
		}

		return PurgeResult::ok('varnish', $count, 200);
	}
}
