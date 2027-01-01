<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds SSRF-hardened HTTP clients with bounded timeouts and redirects disabled
 * for outbound email relay API providers.
 */
final readonly class EmailHttpClientFactory
{
	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	public function create(float $timeout = 10.0, float $maxDuration = 20.0): HttpClientInterface
	{
		$client = $this->httpClient instanceof MockHttpClient ?
			$this->httpClient :
			new NoPrivateNetworkHttpClient($this->httpClient);

		return $client->withOptions([
			'timeout' => $timeout,
			'max_duration' => $maxDuration,
			'max_redirects' => 0,
		]);
	}

	public function assertHttpsUrl(string $url): string
	{
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false, allowFragment: false)) {
			throw new \InvalidArgumentException(sprintf('Email relay endpoint "%s" must be a valid HTTPS URL without embedded credentials.', $url));
		}

		return $url;
	}
}
