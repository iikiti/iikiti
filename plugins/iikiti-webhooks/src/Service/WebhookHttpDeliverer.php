<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Webhooks\Dto\WebhookHttpResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Executes SSRF-hardened outbound webhook HTTP POST requests with disabled
 * redirects and a hard 4 KiB response body read cap.
 */
final readonly class WebhookHttpDeliverer implements ResetInterface
{
	public const MAX_RESPONSE_BODY_BYTES = 4096;

	/** @var list<string> */
	private const ALLOWED_RESPONSE_HEADERS = [
		'content-type',
		'retry-after',
		'x-request-id',
		'cf-ray',
	];

	private HttpClientInterface $client;

	public function __construct(
		HttpClientInterface $httpClient,
		#[Autowire('%iikiti_webhooks_allow_private_network%')]
		bool $allowPrivateNetwork = false,
		#[Autowire('%iikiti_webhooks_allow_http%')]
		private bool $allowHttp = false,
	) {
		$this->client = $allowPrivateNetwork ? $httpClient : new NoPrivateNetworkHttpClient($httpClient);
	}

	#[\Override]
	public function reset(): void
	{
		if ($this->client instanceof ResetInterface) {
			$this->client->reset();
		}
	}

	/**
	 * @param array<string,string> $headers
	 */
	public function send(string $url, array $headers, string $body, int $timeoutSeconds = 10): WebhookHttpResult
	{
		$allowedSchemes = $this->allowHttp ? ['https', 'http'] : ['https'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, $allowedSchemes, allowCredentials: false, allowFragment: false);
		if (null === $parsed) {
			return new WebhookHttpResult(
				httpStatus: null,
				durationMs: 0,
				responseHeadersExcerpt: null,
				responseBodyExcerpt: null,
				errorMessage: 'Blocked outbound webhook: URL scheme must be https://.',
				ssrfBlocked: true,
			);
		}
		$url = $parsed->toAsciiString();

		$clampedTimeout = max(1, min(30, $timeoutSeconds));
		$startedAt = hrtime(true);

		try {
			$response = $this->client->request('POST', $url, [
				'headers' => $headers,
				'body' => $body,
				'timeout' => $clampedTimeout,
				'max_duration' => $clampedTimeout,
				'max_redirects' => 0,
				'buffer' => false,
			]);

			$statusCode = $response->getStatusCode();
			$rawHeaders = $response->getHeaders(false);
			$headersExcerpt = $this->extractAllowedHeaders($rawHeaders);
			$retryAfter = $this->parseRetryAfter($rawHeaders['retry-after'][0] ?? null);

			$bodyBuffer = '';
			foreach ($this->client->stream($response, $clampedTimeout) as $chunk) {
				if ($chunk->isTimeout()) {
					throw new \RuntimeException('Timed out while reading webhook response body.');
				}
				if ($chunk->isLast()) {
					break;
				}
				$content = $chunk->getContent();
				if ('' !== $content) {
					$remaining = self::MAX_RESPONSE_BODY_BYTES - strlen($bodyBuffer);
					if ($remaining > 0) {
						$bodyBuffer .= substr($content, 0, $remaining);
					}
					if (strlen($bodyBuffer) >= self::MAX_RESPONSE_BODY_BYTES) {
						$response->cancel();
						break;
					}
				}
			}

			$durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
			$sanitizedBody = '' !== $bodyBuffer ? $this->sanitizeUtf8($bodyBuffer) : null;
			$error = ($statusCode >= 200 && $statusCode < 300) ?
				null :
				sprintf('Remote endpoint responded with HTTP %d.', $statusCode);

			return new WebhookHttpResult(
				httpStatus: $statusCode,
				durationMs: $durationMs,
				responseHeadersExcerpt: [] !== $headersExcerpt ? $headersExcerpt : null,
				responseBodyExcerpt: $sanitizedBody,
				errorMessage: $error,
				ssrfBlocked: false,
				retryAfterSeconds: $retryAfter,
			);
		} catch (TransportExceptionInterface $exception) {
			$durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
			$message = $exception->getMessage();
			$isSsrf = str_contains(strtolower($message), 'private') ||
				str_contains(strtolower($message), 'reserved') ||
				str_contains(strtolower($message), 'blocked');

			return new WebhookHttpResult(
				httpStatus: null,
				durationMs: $durationMs,
				responseHeadersExcerpt: null,
				responseBodyExcerpt: null,
				errorMessage: mb_substr($message, 0, 500),
				ssrfBlocked: $isSsrf,
			);
		} catch (\Throwable $exception) {
			$durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

			return new WebhookHttpResult(
				httpStatus: null,
				durationMs: $durationMs,
				responseHeadersExcerpt: null,
				responseBodyExcerpt: null,
				errorMessage: mb_substr($exception->getMessage(), 0, 500),
			);
		}
	}

	/**
	 * @param array<string,list<string>> $rawHeaders
	 *
	 * @return array<string,string>
	 */
	private function extractAllowedHeaders(array $rawHeaders): array
	{
		$excerpt = [];
		foreach (self::ALLOWED_RESPONSE_HEADERS as $name) {
			if (isset($rawHeaders[$name][0]) && '' !== $rawHeaders[$name][0]) {
				$excerpt[$name] = mb_substr($rawHeaders[$name][0], 0, 255);
			}
		}

		return $excerpt;
	}

	private function parseRetryAfter(?string $value): ?int
	{
		if (null === $value || '' === trim($value)) {
			return null;
		}
		$trimmed = trim($value);
		if (ctype_digit($trimmed)) {
			return max(0, (int) $trimmed);
		}
		$timestamp = strtotime($trimmed);
		if (false === $timestamp) {
			return null;
		}

		return max(0, $timestamp - time());
	}

	private function sanitizeUtf8(string $input): string
	{
		return mb_convert_encoding($input, 'UTF-8', 'UTF-8');
	}
}
