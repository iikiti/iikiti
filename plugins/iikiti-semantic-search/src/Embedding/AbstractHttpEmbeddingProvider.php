<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Shared SSRF-safe HTTP request and vector-validation helpers for built-in
 * embedding provider adapters.
 */
abstract class AbstractHttpEmbeddingProvider implements EmbeddingProviderInterface
{
	public function __construct(
		protected readonly HttpClientInterface $httpClient,
	) {
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	protected function postJson(
		string $url,
		array $options,
		SemanticSearchConfig $config,
	): array {
		try {
			$resolved = SemanticSearchConfig::validateAndResolveEndpointUrl($url, 'endpoint', resolveDns: true);
		} catch (\InvalidArgumentException $exception) {
			throw new EmbeddingProviderException($exception->getMessage(), retryable: false, previous: $exception);
		}

		$requestOptions = array_merge($options, [
			'max_redirects' => 0,
			'timeout' => max(0.5, $config->queryTimeoutMs / 1000.0),
		]);
		if (null !== $resolved['resolvedIp']) {
			$requestOptions['resolve'] = [$resolved['host'] => $resolved['resolvedIp']];
		}

		try {
			$response = $this->httpClient->request('POST', $url, $requestOptions);
			$status = $response->getStatusCode();
			$rawBody = $response->getContent(false);
		} catch (TransportExceptionInterface $exception) {
			throw new EmbeddingProviderException(
				sprintf('%s embedding request failed: %s', $this->getLabel(), $exception->getMessage()),
				retryable: true,
				previous: $exception,
			);
		} catch (\Throwable $exception) {
			throw new EmbeddingProviderException(
				sprintf('%s embedding request error: %s', $this->getLabel(), $exception->getMessage()),
				retryable: false,
				previous: $exception,
			);
		}

		if ($status >= 400) {
			$retryable = 429 === $status || $status >= 500;
			throw new EmbeddingProviderException(
				sprintf('%s embedding API returned HTTP %d.', $this->getLabel(), $status),
				retryable: $retryable,
				code: $status,
			);
		}

		try {
			$decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new EmbeddingProviderException(
				sprintf('%s returned invalid JSON response.', $this->getLabel()),
				retryable: false,
				previous: $exception,
			);
		}

		if (!is_array($decoded)) {
			throw new EmbeddingProviderException(sprintf('%s returned unexpected response payload.', $this->getLabel()));
		}

		return $decoded;
	}

	/**
	 * Validate vector dimensionality, numeric finiteness, and non-zero L2 norm.
	 *
	 * @return list<float>
	 */
	protected function validateVector(mixed $rawVector, int $expectedDimensions): array
	{
		if (!is_array($rawVector) || count($rawVector) !== $expectedDimensions) {
			$actual = is_array($rawVector) ? count($rawVector) : 0;
			throw new EmbeddingProviderException(sprintf(
				'%s returned %d embedding dimensions, expected %d.',
				$this->getLabel(),
				$actual,
				$expectedDimensions,
			));
		}

		$vector = [];
		$normSquared = 0.0;
		foreach ($rawVector as $value) {
			if (!is_int($value) && !is_float($value)) {
				throw new EmbeddingProviderException(sprintf('%s returned non-numeric embedding value.', $this->getLabel()));
			}
			$float = (float) $value;
			if (!is_finite($float)) {
				throw new EmbeddingProviderException(sprintf('%s returned non-finite embedding value.', $this->getLabel()));
			}
			$normSquared += $float * $float;
			$vector[] = $float;
		}

		if ($normSquared <= 0.0) {
			throw new EmbeddingProviderException(sprintf('%s returned a zero-norm embedding vector.', $this->getLabel()));
		}

		return $vector;
	}
}
