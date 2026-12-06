<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Client;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Akismet REST API v1.1 client using POST body key/api_key parameters
 * over https://rest.akismet.com/1.1/* (avoids leaking keys in DNS/SNI).
 */
final readonly class AkismetClient
{
	private const BASE_URL = 'https://rest.akismet.com/1.1';
	private const USER_AGENT = 'iikiti CMS/1.0 | Akismet/1.0';
	private const TIMEOUT_SECONDS = 3.0;
	private const MAX_DURATION_SECONDS = 4.0;

	public function __construct(
		private HttpClientInterface $httpClient,
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * @return array{valid:bool,debugHelp:?string}
	 */
	public function verifyKey(#[\SensitiveParameter] string $apiKey, string $blogUrl): array
	{
		try {
			$response = $this->httpClient->request('POST', self::BASE_URL.'/verify-key', [
				'headers' => ['User-Agent' => self::USER_AGENT],
				'body' => [
					'key' => $apiKey,
					'blog' => $blogUrl,
				],
				'timeout' => self::TIMEOUT_SECONDS,
				'max_duration' => self::MAX_DURATION_SECONDS,
				'max_redirects' => 0,
			]);

			$body = trim($response->getContent(false));
			$headers = $response->getHeaders(false);
			$debugHelp = $headers['x-akismet-debug-help'][0] ?? null;

			return [
				'valid' => 'valid' === strtolower($body),
				'debugHelp' => is_string($debugHelp) && '' !== $debugHelp ? $debugHelp : null,
			];
		} catch (\Throwable $e) {
			$this->logger?->warning('Akismet verify-key transport failure.', ['exception' => $e->getMessage()]);

			return [
				'valid' => false,
				'debugHelp' => 'Unable to reach Akismet verification service.',
			];
		}
	}

	/**
	 * @param array<string,string> $params
	 */
	public function checkComment(#[\SensitiveParameter] string $apiKey, array $params): AkismetCheckResult
	{
		try {
			$response = $this->httpClient->request('POST', self::BASE_URL.'/comment-check', [
				'headers' => ['User-Agent' => self::USER_AGENT],
				'body' => array_merge($params, ['api_key' => $apiKey]),
				'timeout' => self::TIMEOUT_SECONDS,
				'max_duration' => self::MAX_DURATION_SECONDS,
				'max_redirects' => 0,
			]);

			$statusCode = $response->getStatusCode();
			$body = strtolower(trim($response->getContent(false)));
			$headers = $response->getHeaders(false);
			$proTip = strtolower(trim($headers['x-akismet-pro-tip'][0] ?? ''));
			$debugHelp = $headers['x-akismet-debug-help'][0] ?? null;

			if ($statusCode >= 500 || ('true' !== $body && 'false' !== $body)) {
				return new AkismetCheckResult(
					isSpam: false,
					upstreamError: true,
					debugHelp: is_string($debugHelp) && '' !== $debugHelp ? $debugHelp : sprintf('Unexpected Akismet response (HTTP %d).', $statusCode),
				);
			}

			return new AkismetCheckResult(
				isSpam: 'true' === $body,
				proTipDiscard: 'discard' === $proTip,
				upstreamError: false,
				debugHelp: is_string($debugHelp) && '' !== $debugHelp ? $debugHelp : null,
			);
		} catch (\Throwable $e) {
			$this->logger?->warning('Akismet comment-check transport failure.', ['exception' => $e->getMessage()]);

			return new AkismetCheckResult(
				isSpam: false,
				upstreamError: true,
				debugHelp: 'Unable to reach Akismet verification service.',
			);
		}
	}

	/**
	 * @param array<string,string> $params
	 */
	public function submitSpam(#[\SensitiveParameter] string $apiKey, array $params): bool
	{
		return $this->submitFeedback('/submit-spam', $apiKey, $params);
	}

	/**
	 * @param array<string,string> $params
	 */
	public function submitHam(#[\SensitiveParameter] string $apiKey, array $params): bool
	{
		return $this->submitFeedback('/submit-ham', $apiKey, $params);
	}

	/**
	 * @param array<string,string> $params
	 */
	private function submitFeedback(string $endpoint, #[\SensitiveParameter] string $apiKey, array $params): bool
	{
		try {
			$response = $this->httpClient->request('POST', self::BASE_URL.$endpoint, [
				'headers' => ['User-Agent' => self::USER_AGENT],
				'body' => array_merge($params, ['api_key' => $apiKey]),
				'timeout' => self::TIMEOUT_SECONDS,
				'max_duration' => self::MAX_DURATION_SECONDS,
				'max_redirects' => 0,
			]);

			return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
		} catch (\Throwable $e) {
			$this->logger?->warning('Akismet feedback transport failure.', ['endpoint' => $endpoint, 'exception' => $e->getMessage()]);

			return false;
		}
	}
}
