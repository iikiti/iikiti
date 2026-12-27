<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationCrowdin\Client;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * SSRF-hardened Crowdin API v2 HTTP client.
 * Enforces HTTPS origin-only host allowlisting (`api.crowdin.com` or single-label
 * `<org>.api.crowdin.com`), `max_redirects: 0`, bounded timeouts, and
 * `NoPrivateNetworkHttpClient`.
 */
final class CrowdinClient
{
	private const DEFAULT_ENDPOINT = 'https://api.crowdin.com';
	private const TIMEOUT_SECONDS = 20.0;
	private const SUBDOMAIN_REGEX = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.api\.crowdin\.com$/';

	private readonly HttpClientInterface $httpClient;

	public function __construct(?HttpClientInterface $httpClient = null)
	{
		$this->httpClient = $httpClient ?? new NoPrivateNetworkHttpClient(HttpClient::create());
	}

	public static function assertAllowedEndpoint(string $endpoint): string
	{
		$normalized = rtrim(trim($endpoint), '/');
		$url = UriHelper::parseAbsoluteAuthorityUrl(
			$normalized,
			['https'],
			allowCredentials: false,
			allowQuery: false,
			allowFragment: false,
		);
		if (null === $url || null !== $url->getPort() || !in_array($url->getPath(), ['', '/'], true)) {
			throw new \InvalidArgumentException('Crowdin endpoint must be a valid HTTPS origin URL without port, path, query, fragment, or credentials.');
		}
		$host = strtolower($url->getAsciiHost() ?? '');
		if ('api.crowdin.com' !== $host && 1 !== preg_match(self::SUBDOMAIN_REGEX, $host)) {
			throw new \InvalidArgumentException(sprintf('Crowdin host "%s" is not in the allowlist.', $host));
		}

		return 'https://'.$host;
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	public function testConnection(string $token, int $projectId, string $endpoint = self::DEFAULT_ENDPOINT): array
	{
		$base = self::assertAllowedEndpoint($endpoint);
		$response = $this->httpClient->request('GET', sprintf('%s/api/v2/projects/%d', $base, $projectId), [
			'headers' => ['Authorization' => 'Bearer '.$token],
			'timeout' => self::TIMEOUT_SECONDS,
			'max_redirects' => 0,
		]);
		$status = $response->getStatusCode();
		if ($status >= 200 && $status < 300) {
			$data = $response->toArray(false);
			$name = is_string($data['data']['name'] ?? null) ? $data['data']['name'] : ('#'.$projectId);

			return ['ok' => true, 'message' => sprintf('Connected to Crowdin project "%s".', $name)];
		}

		return ['ok' => false, 'message' => sprintf('Crowdin returned HTTP %d.', $status)];
	}

	public static function verifyWebhookSignature(
		string $rawBody,
		string $signatureHeader,
		string $secret,
		?int $timestamp = null,
		int $maxSkewSeconds = 300,
	): bool {
		if ('' === $secret || '' === $signatureHeader) {
			return false;
		}
		if (null !== $timestamp && abs(time() - $timestamp) > $maxSkewSeconds) {
			return false;
		}

		$expected = hash_hmac('sha256', $rawBody, $secret);
		$provided = str_starts_with($signatureHeader, 'sha256=') ?
			substr($signatureHeader, 7) :
			$signatureHeader;

		return hash_equals($expected, strtolower(trim($provided)));
	}
}
