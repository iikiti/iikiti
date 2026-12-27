<?php

declare(strict_types=1);

namespace iikiti\Extension\StorageS3\Backup;

use iikiti\CMS\Backup\BackupDestinationInterface;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\StorageS3\Service\AwsSigV4Signer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S3-compatible backup destination reusing `AwsSigV4Signer` with separate
 * `BACKUP_S3_*` settings. Production credentials should allow Put/Get/List only
 * (no Delete); prune/GC runs on the DR host with separate credentials.
 */
final class S3BackupDestination implements BackupDestinationInterface
{
	/** @var array<string, \DateTimeImmutable> */
	private array $lastModifiedCache = [];

	private readonly string $validatedEndpoint;

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		private readonly AwsSigV4Signer $signer,
		string $endpoint,
		private readonly string $bucket,
		private readonly string $region,
		private readonly string $accessKeyId,
		#[\SensitiveParameter]
		private readonly string $secretAccessKey,
		private readonly string $prefix = 'backups/',
		private readonly ?string $sseHeader = 'AES256',
		private readonly string $name = 's3',
		bool $allowInsecureHttp = false,
	) {
		$allowedSchemes = $allowInsecureHttp ? ['https', 'http'] : ['https'];
		$normalized = UriHelper::parseAbsoluteAuthorityUrl($endpoint, $allowedSchemes, allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $normalized) {
			throw new \InvalidArgumentException('S3 backup endpoint must be a valid HTTPS URL without credentials, query, or fragment.');
		}
		$this->validatedEndpoint = rtrim($endpoint, '/');
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function put(string $path, $stream): void
	{
		$key = $this->objectKey($path);
		$url = $this->objectUrl($key);
		$body = stream_get_contents($stream);
		if (false === $body) {
			throw new \RuntimeException('Failed reading backup stream for S3 upload.');
		}

		$headers = ['Content-Type' => 'application/octet-stream'];
		if (null !== $this->sseHeader && '' !== $this->sseHeader) {
			$headers['x-amz-server-side-encryption'] = $this->sseHeader;
		}
		$signed = $this->signer->signRequest('PUT', $url, $this->region, $this->accessKeyId, $this->secretAccessKey, $headers, $body);
		$response = $this->httpClient->request('PUT', $url, [
			'headers' => $signed,
			'body' => $body,
			'max_redirects' => 0,
			'timeout' => 60.0,
		]);
		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('S3 backup PUT failed with HTTP %d.', $status));
		}
	}

	public function get(string $path)
	{
		$url = $this->objectUrl($this->objectKey($path));
		$signed = $this->signer->signRequest('GET', $url, $this->region, $this->accessKeyId, $this->secretAccessKey);
		$response = $this->httpClient->request('GET', $url, ['headers' => $signed, 'max_redirects' => 0, 'timeout' => 60.0]);
		if (200 !== $response->getStatusCode()) {
			throw new \RuntimeException(sprintf('S3 backup GET failed with HTTP %d.', $response->getStatusCode()));
		}

		$temp = fopen('php://temp', 'r+b');
		if (false === $temp) {
			throw new \RuntimeException('Unable to allocate temporary buffer.');
		}
		foreach ($this->httpClient->stream($response) as $chunk) {
			fwrite($temp, $chunk->getContent());
		}
		rewind($temp);

		return $temp;
	}

	public function exists(string $path): bool
	{
		$url = $this->objectUrl($this->objectKey($path));
		$signed = $this->signer->signRequest('HEAD', $url, $this->region, $this->accessKeyId, $this->secretAccessKey);
		$response = $this->httpClient->request('HEAD', $url, ['headers' => $signed, 'max_redirects' => 0, 'timeout' => 30.0]);

		return 200 === $response->getStatusCode();
	}

	public function list(string $prefix = ''): array
	{
		$fullPrefix = ltrim($this->prefix, '/').ltrim($prefix, '/');
		$stripLen = strlen(ltrim($this->prefix, '/'));
		$keys = [];
		$continuationToken = null;

		do {
			$url = sprintf(
				'%s/%s?list-type=2&prefix=%s',
				$this->validatedEndpoint,
				rawurlencode($this->bucket),
				rawurlencode($fullPrefix),
			);
			if (null !== $continuationToken) {
				$url .= '&continuation-token='.rawurlencode($continuationToken);
			}
			$signed = $this->signer->signRequest('GET', $url, $this->region, $this->accessKeyId, $this->secretAccessKey);
			$response = $this->httpClient->request('GET', $url, ['headers' => $signed, 'max_redirects' => 0, 'timeout' => 30.0]);
			if (200 !== $response->getStatusCode()) {
				throw new \RuntimeException(sprintf('S3 backup LIST failed with HTTP %d.', $response->getStatusCode()));
			}

			$xml = @simplexml_load_string($response->getContent(), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
			if (false === $xml) {
				break;
			}
			foreach ($xml->Contents ?? [] as $content) {
				$k = (string) ($content->Key ?? '');
				if ('' !== $k) {
					$rel = substr($k, $stripLen);
					$keys[] = $rel;
					$lm = (string) ($content->LastModified ?? '');
					if ('' !== $lm) {
						try {
							$this->lastModifiedCache[$rel] = new \DateTimeImmutable($lm);
						} catch (\Throwable) {
						}
					}
				}
			}
			$isTruncated = 'true' === strtolower((string) ($xml->IsTruncated ?? 'false'));
			$nextToken = (string) ($xml->NextContinuationToken ?? '');
			$continuationToken = ($isTruncated && '' !== $nextToken) ? $nextToken : null;
		} while (null !== $continuationToken);

		sort($keys, SORT_STRING);

		return $keys;
	}

	public function delete(string $path): void
	{
		$url = $this->objectUrl($this->objectKey($path));
		$signed = $this->signer->signRequest('DELETE', $url, $this->region, $this->accessKeyId, $this->secretAccessKey);
		$response = $this->httpClient->request('DELETE', $url, ['headers' => $signed, 'max_redirects' => 0, 'timeout' => 30.0]);
		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('S3 backup DELETE failed with HTTP %d.', $status));
		}
	}

	public function lastModified(string $path): ?\DateTimeImmutable
	{
		$clean = ltrim(str_replace('\\', '/', $path), '/');
		if (isset($this->lastModifiedCache[$clean])) {
			return $this->lastModifiedCache[$clean];
		}

		$url = $this->objectUrl($this->objectKey($path));
		$signed = $this->signer->signRequest('HEAD', $url, $this->region, $this->accessKeyId, $this->secretAccessKey);
		$response = $this->httpClient->request('HEAD', $url, ['headers' => $signed, 'max_redirects' => 0, 'timeout' => 30.0]);
		if (200 !== $response->getStatusCode()) {
			return null;
		}
		$headers = $response->getHeaders(false);
		$lm = $headers['last-modified'][0] ?? null;
		if (!is_string($lm) || '' === $lm) {
			return null;
		}
		try {
			$dt = new \DateTimeImmutable($lm);
			$this->lastModifiedCache[$clean] = $dt;

			return $dt;
		} catch (\Throwable) {
			return null;
		}
	}

	private function objectKey(string $path): string
	{
		$clean = ltrim(str_replace('\\', '/', $path), '/');
		if ('' === $clean || str_contains($clean, '..') || str_contains($clean, "\0")) {
			throw new \InvalidArgumentException(sprintf('Invalid S3 backup path "%s".', $path));
		}

		return ltrim(rtrim($this->prefix, '/').'/'.$clean, '/');
	}

	private function objectUrl(string $key): string
	{
		$encoded = implode('/', array_map('rawurlencode', explode('/', $key)));

		return sprintf('%s/%s/%s', $this->validatedEndpoint, rawurlencode($this->bucket), $encoded);
	}
}
