<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationDeepL\Client;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * SSRF-hardened DeepL API v2 HTTP client.
 * Enforces strict origin-only host allowlisting via `UriHelper`, `max_redirects: 0`,
 * bounded timeouts, and `NoPrivateNetworkHttpClient`.
 */
final class DeepLClient
{
	public const ALLOWED_HOSTS = [
		'api.deepl.com',
		'api-free.deepl.com',
	];

	private const DEFAULT_ENDPOINT = 'https://api-free.deepl.com';
	private const TIMEOUT_SECONDS = 15.0;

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
			throw new \InvalidArgumentException('DeepL endpoint must be a valid HTTPS origin URL without port, path, query, fragment, or credentials.');
		}
		$host = strtolower($url->getAsciiHost() ?? '');
		if (!in_array($host, self::ALLOWED_HOSTS, true)) {
			throw new \InvalidArgumentException(sprintf('DeepL host "%s" is not in the allowlist.', $host));
		}

		return 'https://'.$host;
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	public function testUsage(string $apiKey, string $endpoint = self::DEFAULT_ENDPOINT): array
	{
		$base = self::assertAllowedEndpoint($endpoint);
		$response = $this->httpClient->request('GET', $base.'/v2/usage', [
			'headers' => ['Authorization' => 'DeepL-Auth-Key '.$apiKey],
			'timeout' => self::TIMEOUT_SECONDS,
			'max_redirects' => 0,
		]);
		$status = $response->getStatusCode();
		if ($status >= 200 && $status < 300) {
			$data = $response->toArray(false);
			$used = (int) ($data['character_count'] ?? 0);
			$limit = (int) ($data['character_limit'] ?? 0);

			return ['ok' => true, 'message' => sprintf('Connected to DeepL (%d / %d characters used).', $used, $limit)];
		}

		return ['ok' => false, 'message' => sprintf('DeepL returned HTTP %d.', $status)];
	}

	/**
	 * @param list<string> $texts
	 *
	 * @return list<string>
	 */
	public function translateTexts(
		string $apiKey,
		array $texts,
		string $sourceLocale,
		string $targetLocale,
		string $endpoint = self::DEFAULT_ENDPOINT,
		bool $preserveHtml = true,
		?string $formality = null,
		?string $glossaryId = null,
	): array {
		if ([] === $texts) {
			return [];
		}
		$base = self::assertAllowedEndpoint($endpoint);
		$payload = [
			'text' => $texts,
			'source_lang' => self::toDeepLLanguage($sourceLocale, isTarget: false),
			'target_lang' => self::toDeepLLanguage($targetLocale, isTarget: true),
		];
		if ($preserveHtml) {
			$payload['tag_handling'] = 'html';
		}
		if (null !== $formality && '' !== $formality) {
			$payload['formality'] = $formality;
		}
		if (null !== $glossaryId && '' !== $glossaryId) {
			$payload['glossary_id'] = $glossaryId;
		}

		$response = $this->httpClient->request('POST', $base.'/v2/translate', [
			'headers' => [
				'Authorization' => 'DeepL-Auth-Key '.$apiKey,
				'Content-Type' => 'application/json',
			],
			'json' => $payload,
			'timeout' => self::TIMEOUT_SECONDS,
			'max_redirects' => 0,
		]);
		$data = $response->toArray(true);
		$rows = is_array($data['translations'] ?? null) ? $data['translations'] : [];

		$out = [];
		foreach ($rows as $row) {
			$out[] = is_array($row) && is_string($row['text'] ?? null) ? $row['text'] : '';
		}

		return $out;
	}

	/**
	 * Maps a canonical BCP 47 tag to a DeepL language code.
	 * Bare `en` / `pt` target tags are mapped to `EN-US` / `PT-PT` (DeepL v2 requirement).
	 */
	public static function toDeepLLanguage(string $bcp47, bool $isTarget): string
	{
		$upper = strtoupper(str_replace('_', '-', trim($bcp47)));
		if ($isTarget) {
			if (str_starts_with($upper, 'EN-GB')) {
				return 'EN-GB';
			}
			if ('EN' === $upper || str_starts_with($upper, 'EN-')) {
				return 'EN-US';
			}
			if (str_starts_with($upper, 'PT-BR')) {
				return 'PT-BR';
			}
			if ('PT' === $upper || str_starts_with($upper, 'PT-')) {
				return 'PT-PT';
			}
		}

		$parts = explode('-', $upper);

		return $parts[0];
	}
}
