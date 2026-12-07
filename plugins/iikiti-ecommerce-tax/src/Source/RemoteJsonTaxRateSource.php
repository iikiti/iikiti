<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Source;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Contract\TaxRateDataset;
use iikiti\Extension\EcommerceCore\Contract\TaxRateRecord;
use iikiti\Extension\EcommerceCore\Contract\TaxRateSourceInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxSourceConfigDto;
use iikiti\Extension\EcommerceCore\Contract\TaxUpdateCheckResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Downloads versioned JSON tax rate feeds over HTTPS with UriHelper SSRF/redirect/size guards.
 */
final class RemoteJsonTaxRateSource implements TaxRateSourceInterface
{
	private const MAX_PAYLOAD_BYTES = 10_485_760; // 10 MB

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'remote_json';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Remote JSON Tax Rate Feed';
	}

	#[\Override]
	public function checkForUpdates(TaxSourceConfigDto $config): TaxUpdateCheckResult
	{
		[$url, $resolve] = $this->validateAndResolveEndpointUrl($config->endpointUrl);
		$headers = $this->buildHeaders($config);

		$options = [
			'headers' => $headers,
			'max_redirects' => 0,
			'timeout' => 10.0,
		];
		if ([] !== $resolve) {
			$options['resolve'] = $resolve;
		}
		$response = $this->httpClient->request('HEAD', $url, $options);

		$status = $response->getStatusCode();
		if (304 === $status) {
			return new TaxUpdateCheckResult(
				hasUpdate: false,
				remoteVersion: $config->datasetVersion,
				etag: $config->etag,
				lastModifiedHeader: $config->lastModifiedHeader,
				message: 'Not modified (HTTP 304).',
			);
		}
		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('Tax source update check failed with HTTP %d.', $status));
		}

		$respHeaders = $response->getHeaders(false);
		$etag = $respHeaders['etag'][0] ?? null;
		$lastMod = $respHeaders['last-modified'][0] ?? null;
		$hasUpdate = (null !== $etag && $etag !== $config->etag) ||
			(null !== $lastMod && $lastMod !== $config->lastModifiedHeader) ||
			(null === $etag && null === $lastMod);

		return new TaxUpdateCheckResult(
			hasUpdate: $hasUpdate,
			etag: $etag,
			lastModifiedHeader: $lastMod,
			message: $hasUpdate ? 'Update available.' : 'Up to date.',
		);
	}

	#[\Override]
	public function downloadRates(TaxSourceConfigDto $config): TaxRateDataset
	{
		[$url, $resolve] = $this->validateAndResolveEndpointUrl($config->endpointUrl);
		$headers = $this->buildHeaders($config);

		$options = [
			'headers' => $headers,
			'max_redirects' => 0,
			'timeout' => 20.0,
		];
		if ([] !== $resolve) {
			$options['resolve'] = $resolve;
		}
		$response = $this->httpClient->request('GET', $url, $options);

		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('Tax rate download failed with HTTP %d.', $status));
		}

		// Stream response chunks and abort immediately if cumulative size exceeds 10 MB.
		$body = '';
		$bytesRead = 0;
		foreach ($this->httpClient->stream($response) as $chunk) {
			$content = $chunk->getContent();
			$bytesRead += strlen($content);
			if ($bytesRead > self::MAX_PAYLOAD_BYTES) {
				$response->cancel();
				throw new \RuntimeException('Tax rate dataset exceeds maximum allowed size of 10 MB.');
			}
			$body .= $content;
		}

		$decoded = json_decode($body, true);
		if (!is_array($decoded) || !isset($decoded['rates']) || !is_array($decoded['rates'])) {
			throw new \RuntimeException('Invalid tax rate dataset schema: expected top-level "rates" array.');
		}

		$version = isset($decoded['version']) && is_string($decoded['version']) ? substr(trim($decoded['version']), 0, 64) : date('YmdHis');
		$records = [];
		foreach ($decoded['rates'] as $idx => $row) {
			if (!is_array($row)) {
				throw new \RuntimeException(sprintf('Invalid rate entry at index %d.', (int) $idx));
			}
			$level = is_string($row['level'] ?? null) ? $row['level'] : '';
			$country = is_string($row['country_code'] ?? null) ? strtoupper(trim($row['country_code'])) : '';
			$ratePpm = isset($row['rate_ppm']) && is_int($row['rate_ppm']) ? $row['rate_ppm'] : -1;
			$label = is_string($row['label'] ?? null) ? trim($row['label']) : '';

			if (!in_array($level, [TaxRateRecord::LEVEL_NATIONAL, TaxRateRecord::LEVEL_REGIONAL, TaxRateRecord::LEVEL_LOCAL], true)) {
				throw new \RuntimeException(sprintf('Invalid level "%s" at index %d.', $level, (int) $idx));
			}
			if (2 !== strlen($country)) {
				throw new \RuntimeException(sprintf('Invalid country_code at index %d.', (int) $idx));
			}
			if ($ratePpm < 0 || $ratePpm > 1000000) {
				throw new \RuntimeException(sprintf('Invalid rate_ppm at index %d.', (int) $idx));
			}
			if ('' === $label) {
				throw new \RuntimeException(sprintf('Missing label at index %d.', (int) $idx));
			}

			$records[] = new TaxRateRecord(
				taxClassCode: is_string($row['tax_class_code'] ?? null) ? $row['tax_class_code'] : 'standard',
				level: $level,
				countryCode: $country,
				regionCode: is_string($row['region_code'] ?? null) ? $row['region_code'] : null,
				postalPrefix: is_string($row['postal_prefix'] ?? null) ? $row['postal_prefix'] : null,
				ratePpm: $ratePpm,
				isCompound: (bool) ($row['is_compound'] ?? false),
				priority: is_int($row['priority'] ?? null) ? $row['priority'] : 0,
				label: $label,
				effectiveFrom: is_string($row['effective_from'] ?? null) ? new \DateTimeImmutable($row['effective_from']) : null,
				effectiveTo: is_string($row['effective_to'] ?? null) ? new \DateTimeImmutable($row['effective_to']) : null,
			);
		}

		$respHeaders = $response->getHeaders(false);

		return new TaxRateDataset(
			version: $version,
			records: $records,
			etag: $respHeaders['etag'][0] ?? null,
			lastModifiedHeader: $respHeaders['last-modified'][0] ?? null,
		);
	}

	/**
	 * @return array{0: string, 1: array<string, string>}
	 */
	private function validateAndResolveEndpointUrl(?string $url): array
	{
		if (null === $url || '' === trim($url)) {
			throw new \InvalidArgumentException('Tax source endpoint URL is not configured.');
		}
		$allowedSchemes = 'prod' === $this->environment ? ['https'] : ['http', 'https'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, $allowedSchemes, allowCredentials: false);
		if (null === $parsed) {
			throw new \InvalidArgumentException('Tax source endpoint URL failed security validation.');
		}
		$host = strtolower((string) $parsed->getAsciiHost());
		$resolve = [];
		if ('prod' === $this->environment) {
			if ('' === $host || 'localhost' === $host || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
				throw new \InvalidArgumentException('Tax source endpoint host is not allowed in production.');
			}
			if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
				if (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
					throw new \InvalidArgumentException('Private or loopback IP addresses are not allowed in production.');
				}
			} else {
				$records = @dns_get_record($host, DNS_A | DNS_AAAA);
				if (!is_array($records) || [] === $records) {
					throw new \InvalidArgumentException('Tax source endpoint host could not be resolved.');
				}
				$pinnedIp = null;
				foreach ($records as $record) {
					$ip = $record['ip'] ?? $record['ipv6'] ?? null;
					if (!is_string($ip)) {
						continue;
					}
					if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
						throw new \InvalidArgumentException('Tax source endpoint resolves to a private or reserved IP address.');
					}
					$pinnedIp ??= $ip;
				}
				if (null === $pinnedIp) {
					throw new \InvalidArgumentException('Tax source endpoint did not resolve to a public IP address.');
				}
				$resolve[$host] = $pinnedIp;
			}
		}

		return [trim($url), $resolve];
	}

	/**
	 * @return array<string, string>
	 */
	private function buildHeaders(TaxSourceConfigDto $config): array
	{
		$headers = ['Accept' => 'application/json'];
		if (null !== $config->etag) {
			$headers['If-None-Match'] = $config->etag;
		}
		if (null !== $config->lastModifiedHeader) {
			$headers['If-Modified-Since'] = $config->lastModifiedHeader;
		}
		if (null !== $config->apiKey && '' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		return $headers;
	}
}
