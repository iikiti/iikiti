<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\WebPush\Dto\WebPushDeliveryResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * SSRF-hardened Web Push HTTP deliverer with concurrent bounded batch streaming,
 * zero redirects, 10s timeouts, and a hard 4 KiB response body cap.
 */
final readonly class WebPushHttpDeliverer implements ResetInterface
{
	public const int MAX_RESPONSE_BODY_BYTES = 4096;
	public const int MAX_CONCURRENCY = 12;
	public const int MIN_RETRY_AFTER_SECONDS = 5;
	public const int MAX_RETRY_AFTER_SECONDS = 300;

	private HttpClientInterface $client;

	public function __construct(
		HttpClientInterface $httpClient,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
		private bool $allowPrivateNetwork = false,
	) {
		$enforcePublicOnly = 'prod' === $this->environment || !$allowPrivateNetwork;
		$this->client = $enforcePublicOnly ? new NoPrivateNetworkHttpClient($httpClient) : $httpClient;
	}

	#[\Override]
	public function reset(): void
	{
		if ($this->client instanceof ResetInterface) {
			$this->client->reset();
		}
	}

	public function isAllowedEndpoint(string $endpoint): bool
	{
		$allowedSchemes = 'prod' === $this->environment ? ['https'] : ['https', 'http'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl(
			$endpoint,
			$allowedSchemes,
			allowCredentials: false,
			allowFragment: false,
		);
		if (null === $parsed) {
			return false;
		}

		if ('prod' === $this->environment) {
			$host = strtolower($parsed->getAsciiHost() ?? '');
			if ('' === $host || false !== filter_var($host, FILTER_VALIDATE_IP)) {
				return false;
			}
			if (
				'localhost' === $host ||
				str_ends_with($host, '.local') ||
				str_ends_with($host, '.internal') ||
				str_ends_with($host, '.localhost')
			) {
				return false;
			}
			$port = $parsed->getPort();
			if (null !== $port && 443 !== $port) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sends a batch of pre-encrypted Web Push messages concurrently (bounded to MAX_CONCURRENCY).
	 *
	 * @param array<int, array{endpoint: string, authorization: string, body: string, ttl: int, urgency: string, topic?: string|null}> $requests keyed by delivery ID
	 *
	 * @return array<int, WebPushDeliveryResult> keyed by delivery ID
	 */
	public function sendBatch(array $requests, int $timeoutSeconds = 10): array
	{
		$results = [];
		$clampedTimeout = max(1, min(30, $timeoutSeconds));
		$allowedSchemes = 'prod' === $this->environment ? ['https'] : ['https', 'http'];

		$chunks = array_chunk($requests, self::MAX_CONCURRENCY, true);
		foreach ($chunks as $chunk) {
			/** @var array<int, ResponseInterface> $pending */
			$pending = [];
			/** @var array<int, string> $buffers */
			$buffers = [];

			foreach ($chunk as $deliveryId => $item) {
				$parsed = UriHelper::parseAbsoluteAuthorityUrl(
					$item['endpoint'],
					$allowedSchemes,
					allowCredentials: false,
					allowFragment: false,
				);
				if (null === $parsed) {
					$results[$deliveryId] = new WebPushDeliveryResult(
						outcome: 'failed',
						httpStatus: null,
						errorExcerpt: 'Blocked push endpoint: invalid or disallowed URL scheme.',
						ssrfBlocked: true,
					);
					continue;
				}

				$headers = [
					'Authorization' => $item['authorization'],
					'Content-Encoding' => 'aes128gcm',
					'Content-Type' => 'application/octet-stream',
					'TTL' => (string) max(0, min(2419200, $item['ttl'])),
					'Urgency' => in_array($item['urgency'], ['very-low', 'low', 'normal', 'high'], true) ? $item['urgency'] : 'normal',
				];
				$topic = $item['topic'] ?? null;
				if (is_string($topic) && '' !== $topic) {
					$headers['Topic'] = substr($topic, 0, 32);
				}

				try {
					$pending[$deliveryId] = $this->client->request('POST', $parsed->toAsciiString(), [
						'headers' => $headers,
						'body' => $item['body'],
						'timeout' => $clampedTimeout,
						'max_duration' => $clampedTimeout,
						'max_redirects' => 0,
						'buffer' => false,
						'user_data' => $deliveryId,
					]);
					$buffers[$deliveryId] = '';
				} catch (TransportExceptionInterface $e) {
					$results[$deliveryId] = $this->classifyTransportError($e);
				} catch (\Throwable $e) {
					$results[$deliveryId] = new WebPushDeliveryResult(
						outcome: 'failed',
						httpStatus: null,
						errorExcerpt: mb_substr($e->getMessage(), 0, 250),
					);
				}
			}

			if ([] === $pending) {
				continue;
			}

			foreach ($this->client->stream($pending, $clampedTimeout) as $response => $chunkResult) {
				$deliveryId = $response->getInfo('user_data');
				if (!is_int($deliveryId) || isset($results[$deliveryId])) {
					continue;
				}

				try {
					if ($chunkResult->isTimeout()) {
						$response->cancel();
						$results[$deliveryId] = new WebPushDeliveryResult(
							outcome: 'failed',
							httpStatus: null,
							errorExcerpt: 'Push endpoint timed out.',
						);
						continue;
					}

					if ($chunkResult->isFirst()) {
						// Reading headers with throw=false prevents ResponseStream from throwing Client/ServerException on 4xx/5xx.
						$response->getHeaders(false);
						continue;
					}

					if ($chunkResult->isLast()) {
						$statusCode = $response->getStatusCode();
						$rawHeaders = $response->getHeaders(false);
						$retryAfter = $this->parseRetryAfter($rawHeaders['retry-after'][0] ?? null);
						$results[$deliveryId] = $this->classifyHttpStatus($statusCode, $buffers[$deliveryId] ?? '', $retryAfter);
						continue;
					}

					$content = $chunkResult->getContent();
					if ('' !== $content) {
						$current = $buffers[$deliveryId] ?? '';
						$remaining = self::MAX_RESPONSE_BODY_BYTES - strlen($current);
						if ($remaining > 0) {
							$buffers[$deliveryId] = $current.substr($content, 0, $remaining);
						}
						if (strlen($buffers[$deliveryId]) >= self::MAX_RESPONSE_BODY_BYTES) {
							$statusCode = $response->getStatusCode();
							$rawHeaders = $response->getHeaders(false);
							$retryAfter = $this->parseRetryAfter($rawHeaders['retry-after'][0] ?? null);
							$response->cancel();
							$results[$deliveryId] = $this->classifyHttpStatus($statusCode, $buffers[$deliveryId], $retryAfter);
						}
					}
				} catch (TransportExceptionInterface $e) {
					$results[$deliveryId] = $this->classifyTransportError($e);
				} catch (\Throwable $e) {
					$results[$deliveryId] = new WebPushDeliveryResult(
						outcome: 'failed',
						httpStatus: null,
						errorExcerpt: mb_substr($e->getMessage(), 0, 250),
					);
				}
			}
		}

		return $results;
	}

	private function classifyHttpStatus(int $statusCode, string $bodyExcerpt, ?int $retryAfter): WebPushDeliveryResult
	{
		if ($statusCode >= 200 && $statusCode < 300) {
			return new WebPushDeliveryResult(outcome: 'sent', httpStatus: $statusCode);
		}

		if (404 === $statusCode || 410 === $statusCode) {
			return new WebPushDeliveryResult(
				outcome: 'gone',
				httpStatus: $statusCode,
				errorExcerpt: sprintf('Subscription expired (HTTP %d).', $statusCode),
			);
		}

		if (429 === $statusCode || 503 === $statusCode) {
			return new WebPushDeliveryResult(
				outcome: 'retrying',
				httpStatus: $statusCode,
				errorExcerpt: sprintf('Push service rate-limited/unavailable (HTTP %d).', $statusCode),
				retryAfterSeconds: $retryAfter ?? 30,
			);
		}

		if (401 === $statusCode || 403 === $statusCode) {
			return new WebPushDeliveryResult(
				outcome: 'failed',
				httpStatus: $statusCode,
				errorExcerpt: sprintf('VAPID authentication mismatch (HTTP %d).', $statusCode),
			);
		}

		$cleanBody = trim((string) preg_replace('/[^\x20-\x7E]/', ' ', mb_substr($bodyExcerpt, 0, 180)));

		return new WebPushDeliveryResult(
			outcome: 'failed',
			httpStatus: $statusCode,
			errorExcerpt: '' !== $cleanBody ?
				sprintf('HTTP %d: %s', $statusCode, $cleanBody) :
				sprintf('Push service responded with HTTP %d.', $statusCode),
		);
	}

	private function classifyTransportError(TransportExceptionInterface $exception): WebPushDeliveryResult
	{
		$message = $exception->getMessage();
		$lower = strtolower($message);
		$isSsrf = str_contains($lower, 'private') ||
			str_contains($lower, 'reserved') ||
			str_contains($lower, 'blocked');

		return new WebPushDeliveryResult(
			outcome: 'failed',
			httpStatus: null,
			errorExcerpt: mb_substr($message, 0, 250),
			ssrfBlocked: $isSsrf,
		);
	}

	private function parseRetryAfter(?string $header): ?int
	{
		if (null === $header || '' === trim($header)) {
			return null;
		}
		$value = trim($header);
		if (ctype_digit($value)) {
			return max(self::MIN_RETRY_AFTER_SECONDS, min(self::MAX_RETRY_AFTER_SECONDS, (int) $value));
		}
		$parsed = strtotime($value);
		if (false === $parsed) {
			return null;
		}

		return max(self::MIN_RETRY_AFTER_SECONDS, min(self::MAX_RETRY_AFTER_SECONDS, $parsed - time()));
	}
}
