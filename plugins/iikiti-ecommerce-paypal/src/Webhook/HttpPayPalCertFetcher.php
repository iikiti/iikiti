<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Webhook;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class HttpPayPalCertFetcher implements PayPalCertFetcherInterface
{
	private const CACHE_TTL_SECONDS = 21600;

	public function __construct(
		private HttpClientInterface $httpClient,
		#[Autowire(service: 'cache.app')]
		private CacheInterface $cache,
	) {
	}

	#[\Override]
	public function fetchPem(string $certUrl): ?string
	{
		$cacheKey = 'iikiti_paypal_webhook_cert_'.hash('sha256', $certUrl);

		try {
			/** @var string|null $pem */
			$pem = $this->cache->get($cacheKey, function (ItemInterface $item) use ($certUrl): ?string {
				$item->expiresAfter(self::CACHE_TTL_SECONDS);
				$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
				$response = $safeClient->request('GET', $certUrl, [
					'max_redirects' => 0,
					'timeout' => 5.0,
				]);
				if (200 !== $response->getStatusCode()) {
					$item->expiresAfter(60);

					return null;
				}
				$content = $response->getContent(false);
				if (!str_contains($content, '-----BEGIN CERTIFICATE-----')) {
					$item->expiresAfter(60);

					return null;
				}

				return $content;
			});

			return is_string($pem) && '' !== $pem ? $pem : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
