<?php

declare(strict_types=1);

namespace iikiti\CMS\Api;

use iikiti\CMS\Async\FiberHttpClient;
use iikiti\CMS\Profiler\AsyncResponseDataCollector;
use iikiti\CMS\Profiler\ProfilerQueryDiagnostics;
use iikiti\CMS\Profiler\RemoteDoctrineDataCollector;
use iikiti\CMS\Telemetry\RuntimeMetrics;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

/** HTTP transport for the application's resource and business-action API. */
final readonly class BusinessApiClient
{
	/** @param array<string,string> $resolve */
	public function __construct(
		private HttpClientInterface $client,
		#[Autowire('%env(string:INTERNAL_API_BASE_URL)%')]
		private string $baseUrl,
		#[Autowire('%kernel.environment%')]
		private string $environment,
		private RuntimeMetrics $metrics = new RuntimeMetrics(),
		#[Autowire('%internal_api_resolve%')]
		private array $resolve = [],
		private ?ProfilerQueryDiagnostics $queryDiagnostics = null,
		private ?RemoteDoctrineDataCollector $remoteDoctrineProfiler = null,
		private ?Profiler $symfonyProfiler = null,
		private ?AsyncResponseDataCollector $asyncProfiler = null,
	) {
		$this->assertBaseUrl($baseUrl);
		$this->assertResolveMap($resolve);
	}

	/**
	 * @param array<string,mixed>|null                                  $body
	 * @param array<string,string|int|float|bool|list<string|int>|null> $query
	 * @param array<string,string>                                      $headers
	 *
	 * @return array<mixed>
	 */
	public function request(
		string $method,
		string $path,
		?string $token = null,
		?array $body = null,
		array $query = [],
		array $headers = [],
		float $timeout = 5.0,
	): array {
		$url = $this->url($path);
		$options = $this->options($token, $body, $query, $headers, $timeout);
		$startedAt = hrtime(true);
		$response = null;
		$status = null;
		$failed = false;

		try {
			$response = $this->client->request(strtoupper($method), $url, $options);
			$status = $this->responseStatus($response);

			return $this->decode($response, $path);
		} catch (HttpExceptionInterface $exception) {
			$status = $this->responseStatus($exception->getResponse());
			$failed = true;
			throw $this->translateHttpException($exception);
		} catch (\Throwable $exception) {
			$failed = true;
			throw $exception;
		} finally {
			$this->recordApiSubrequest($method, $url, $status, $startedAt, $failed, $query);
		}
	}

	/**
	 * @param array<string,mixed>|null                                  $body
	 * @param array<string,string|int|float|bool|list<string|int>|null> $query
	 * @param array<string,string>                                      $headers
	 *
	 * @return array<mixed>
	 */
	public function requestAsync(
		FiberHttpClient $http,
		string $method,
		string $path,
		?string $token = null,
		?array $body = null,
		array $query = [],
		array $headers = [],
		float $timeout = 5.0,
		bool $collectDoctrineQueries = false,
	): array {
		$url = $this->url($path);
		$options = $this->options($token, $body, $query, $headers, $timeout);
		$collectDoctrineQueries = $this->addProfilerQueryHeaders($options, $method, $path, $collectDoctrineQueries);
		$startedAt = hrtime(true);
		$response = null;
		$status = null;
		$failed = false;

		try {
			$response = $http->request(strtoupper($method), $url, $options);
			$status = $this->responseStatus($response);

			return $this->decode($response, $path, $collectDoctrineQueries);
		} catch (HttpExceptionInterface $exception) {
			$status = $this->responseStatus($exception->getResponse());
			$failed = true;
			throw $this->translateHttpException($exception);
		} catch (\Throwable $exception) {
			$failed = true;
			throw $exception;
		} finally {
			$this->recordApiSubrequest($method, $url, $status, $startedAt, $failed, $query);
		}
	}

	public function getBaseUrl(): string
	{
		return rtrim($this->baseUrl, '/');
	}

	/**
	 * @param array<string,string|int|float|bool|list<string|int>|null> $query
	 * @param array<string,string>                                      $headers
	 *
	 * @return array{status:int,headers:array<string,list<string>>,body:string}
	 */
	public function requestRawAsync(
		FiberHttpClient $http,
		string $method,
		string $path,
		?string $token = null,
		array $query = [],
		array $headers = [],
		float $timeout = 30.0,
	): array {
		$url = $this->url($path);
		$options = $this->options($token, null, $query, $headers, $timeout);
		$startedAt = hrtime(true);
		$response = null;
		$status = null;
		$failed = false;

		try {
			$response = $http->request(strtoupper($method), $url, $options);
			$status = $this->responseStatus($response);
		} catch (HttpExceptionInterface $exception) {
			$response = $exception->getResponse();
			$status = $this->responseStatus($response);
			$failed = true;
		} catch (\Throwable $exception) {
			$failed = true;
			throw $exception;
		} finally {
			$this->recordApiSubrequest($method, $url, $status, $startedAt, $failed, $query);
		}

		return [
			'status' => $status ?? 0,
			'headers' => $response->getHeaders(false),
			'body' => $response->getContent(false),
		];
	}

	private function url(string $path): string
	{
		$uri = Uri::parse($path);
		if (null === $uri ||
			!str_starts_with($path, '/api/') ||
			null !== $uri->getScheme() ||
			null !== $uri->getHost() ||
			null !== $uri->getRawQuery() ||
			null !== $uri->getRawFragment() ||
			in_array('..', explode('/', $uri->getPath()), true)) {
			throw new \InvalidArgumentException('Business API paths must be relative /api routes.');
		}

		return rtrim($this->baseUrl, '/').$path;
	}

	/**
	 * @param array<string,mixed>|null                                  $body
	 * @param array<string,string|int|float|bool|list<string|int>|null> $query
	 * @param array<string,string>                                      $extraHeaders
	 *
	 * @return array<string,mixed>
	 */
	private function options(?string $token, ?array $body, array $query, array $extraHeaders, float $timeout): array
	{
		if (!is_finite($timeout) || $timeout < 0.1 || $timeout > 300.0) {
			throw new \InvalidArgumentException('Business API timeout must be between 0.1 and 300 seconds.');
		}
		$headers = ['Accept' => 'application/json'];
		if (null !== $token && '' !== $token) {
			if (strlen($token) > 4096 || str_contains($token, "\r") || str_contains($token, "\n")) {
				throw new \InvalidArgumentException('Invalid user API credential.');
			}
			$headers['X-AUTH-TOKEN'] = $token;
		}
		foreach ($extraHeaders as $name => $value) {
			if (!in_array(strtolower($name), ['x-site-host', 'x-site-scheme', 'x-forwarded-proto', 'x-site-locale', 'x-schedule-trigger', 'x-batch-trigger', 'x-asset-process-trigger', 'x-background-queue-trigger', 'cookie', 'if-none-match', 'if-modified-since', 'range'], true) ||
				strlen($value) > 8192 ||
				str_contains($value, "\r") ||
				str_contains($value, "\n")) {
				throw new \InvalidArgumentException('Unsupported Business API request header.');
			}
			$headers[$name] = $value;
		}

		$options = [
			'headers' => $headers,
			'max_redirects' => 0,
			'timeout' => $timeout,
			'max_duration' => $timeout,
		];
		if ([] !== $this->resolve) {
			$options['resolve'] = $this->resolve;
		}
		if ([] !== $query) {
			$options['query'] = $query;
		}
		if (null !== $body) {
			$options['json'] = $body;
		}

		return $options;
	}

	/** @return array<mixed> */
	private function decode(ResponseInterface $response, ?string $path = null, bool $collectDoctrineQueries = false): array
	{
		try {
			$status = $response->getStatusCode();
		} catch (HttpExceptionInterface $exception) {
			if ($collectDoctrineQueries && null !== $path) {
				$this->recordProfilerQueriesFromError($exception->getResponse(), $path);
			}
			throw $this->translateHttpException($exception);
		}
		if ($status < 200 || $status >= 300) {
			if ($collectDoctrineQueries && null !== $path) {
				$this->recordProfilerQueriesFromError($response, $path);
			}
			throw new BusinessApiException($status, $response->getHeaders(false));
		}

		$data = $response->toArray(false);
		if (null !== $path) {
			$this->extractProfilerQueries($data, $path, $collectDoctrineQueries);
		}

		return $data;
	}

	/** @param array<string,mixed> $options */
	private function addProfilerQueryHeaders(array &$options, string $method, string $path, bool $requested): bool
	{
		if (!$requested || 'dev' !== $this->environment || true !== $this->symfonyProfiler?->isEnabled() || null === $this->queryDiagnostics) {
			return false;
		}
		$headers = $this->queryDiagnostics->requestHeaders($method, $path);
		if ([] === $headers) {
			return false;
		}

		$options['headers'] = array_merge($options['headers'], $headers);

		return true;
	}

	/** @param array<mixed> $data */
	private function extractProfilerQueries(array &$data, string $path, bool $collect): void
	{
		$diagnostics = $data[ProfilerQueryDiagnostics::QUERY_DATA_KEY] ?? null;
		unset($data[ProfilerQueryDiagnostics::QUERY_DATA_KEY]);
		if ($collect) {
			$this->remoteDoctrineProfiler?->record($path, is_array($diagnostics) ? $diagnostics : null);
			if (is_array($diagnostics) && is_array($diagnostics['timings'] ?? null)) {
				$context = is_string($diagnostics['context'] ?? null) ? $diagnostics['context'] : null;
				$this->asyncProfiler?->recordRemoteTimings($path, $context, array_values($diagnostics['timings']));
			}
		}
	}

	private function recordProfilerQueriesFromError(ResponseInterface $response, string $path): void
	{
		try {
			$data = $response->toArray(false);
			$this->extractProfilerQueries($data, $path, true);

			return;
		} catch (\Throwable) {
			// Invalid error payloads cannot carry profiler data; keep the API failure authoritative.
		}

		$this->remoteDoctrineProfiler?->record($path, null);
	}

	private function translateHttpException(HttpExceptionInterface $exception): BusinessApiException
	{
		$response = $exception->getResponse();

		return new BusinessApiException((int) $response->getInfo('http_code'), $response->getHeaders(false));
	}

	private function responseStatus(ResponseInterface $response): ?int
	{
		try {
			return $response->getStatusCode();
		} catch (\Throwable) {
			return null;
		}
	}

	/** @param array<array-key,mixed> $query */
	private function recordApiSubrequest(string $method, string $url, ?int $status, int $startedAt, bool $failed, array $query): void
	{
		$this->metrics->recordApiSubrequest(
			$method,
			$url,
			$status,
			(hrtime(true) - $startedAt) / 1_000_000,
			$failed,
			$query,
		);
	}

	private function assertBaseUrl(string $baseUrl): void
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($baseUrl, ['https', 'http'], allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $parsed || '' !== trim($parsed->getPath(), '/')) {
			throw new \InvalidArgumentException('INTERNAL_API_BASE_URL must be an HTTP(S) origin without credentials, path, query, or fragment.');
		}
		if ('http' === $parsed->getScheme() && 'prod' === $this->environment) {
			throw new \InvalidArgumentException('INTERNAL_API_BASE_URL must use HTTPS in production.');
		}
	}

	/** @param array<string,string> $resolve */
	private function assertResolveMap(array $resolve): void
	{
		foreach ($resolve as $host => $ip) {
			if ('' === $host || false === filter_var($ip, FILTER_VALIDATE_IP)) {
				throw new \InvalidArgumentException('INTERNAL_API_RESOLVE must map hostnames to IP addresses.');
			}
		}
	}
}
