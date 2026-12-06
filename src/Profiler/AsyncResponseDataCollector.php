<?php

declare(strict_types=1);

namespace iikiti\CMS\Profiler;

use iikiti\CMS\Kernel;
use iikiti\CMS\Response\Composition\DomHtmlResponse;
use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Telemetry\RuntimeMetricsSinkInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\KernelInterface;
use Uri\Rfc3986\Uri;

/** Profiler data for Fiber HTTP requests, API calls and composed controller responses. */
final class AsyncResponseDataCollector extends DataCollector implements RuntimeMetricsSinkInterface
{
	private const SENSITIVE_QUERY_COMPONENTS = ['token', 'auth', 'authorization', 'authentication', 'password', 'passwd', 'secret', 'signature', 'sig', 'key', 'credential', 'credentials', 'csrf', 'session'];
	private const MAX_REMOTE_TIMING_REQUESTS = 64;
	private const MAX_REMOTE_TIMINGS_PER_REQUEST = 32;

	public function __construct(
		private readonly ?KernelInterface $kernel = null,
	) {
	}

	public function getName(): string
	{
		return 'iikiti.async_response';
	}

	public function recordHttpRequest(): void
	{
		$data = $this->currentData();
		$data['http_requests'] = ($data['http_requests'] ?? 0) + 1;
		$this->data = $data;
	}

	/** @param array<array-key,mixed> $query */
	public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		$data = $this->currentData();
		$data['async_requests'][] = $this->requestRecord($method, $url, $status, $durationMs, $failed, $query);
		$this->data = $data;
	}

	/** @param array<array-key,mixed> $query */
	public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		$data = $this->currentData();
		$data['api_subrequests'][] = $this->requestRecord($method, $url, $status, $durationMs, $failed, $query);
		$this->data = $data;
	}

	public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
	{
		$data = $this->currentData();
		$data['fiber_groups'][] = [
			'tasks' => $taskCount,
			'work_ms' => round($workTimeMs, 2),
			'wait_ms' => round($waitTimeMs, 2),
			'failures' => $failures,
		];
		$this->data = $data;
	}

	public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
	{
		$data = $this->currentData();
		$data['compositions'][] = [
			'format' => $format instanceof ResponseFragmentFormat ? $format->value : $format,
			'fragments' => $fragmentCount,
		];
		$this->data = $data;
	}

	public function recordCacheLookup(string $cache, bool $hit): void
	{
		if ('rendered_fragments' === $cache) {
			$this->recordRenderedFragmentCache($hit);
		}
	}

	public function recordRenderedFragmentCache(bool $hit): void
	{
		$data = $this->currentData();
		$key = $hit ? 'render_cache_hits' : 'render_cache_misses';
		$data[$key] = ($data[$key] ?? 0) + 1;
		$this->data = $data;
	}

	/** @param array<string,int|float|bool|string> $attributes */
	public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
	{
	}

	/** @param array<string,int|float|bool|string> $attributes */
	public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
	{
	}

	public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
	{
		$data = $this->currentData();
		$data['response'] = [
			'mode' => $response instanceof DomHtmlResponse ?
				'DOM HTML document' :
				($response instanceof JsonResponse ? 'JSON response' : 'standard response body'),
			'content_type' => $response->headers->get('Content-Type') ?? 'unknown',
			'status' => $response->getStatusCode(),
		];
		$data['async_used'] = [] !== ($data['fiber_groups'] ?? []) || (int) ($data['http_requests'] ?? 0) > 0;
		$data['dom_document_reused'] = $response instanceof DomHtmlResponse;
		$data['response_path_used'] = $data['async_used'] || $data['dom_document_reused'] || [] !== ($data['compositions'] ?? []);
		if ($this->kernel instanceof Kernel) {
			$data['plugin_boot'] = $this->kernel->getPluginBootMetrics();
		}
		$this->data = $data;
	}

	/**
	 * @param list<mixed> $timings
	 */
	public function recordRemoteTimings(string $path, ?string $context, array $timings): void
	{
		$data = $this->currentData();
		$existing = is_array($data['remote_timings'] ?? null) ? $data['remote_timings'] : [];
		if (count($existing) >= self::MAX_REMOTE_TIMING_REQUESTS) {
			return;
		}

		$normalized = [];
		foreach ($timings as $entry) {
			if (count($normalized) >= self::MAX_REMOTE_TIMINGS_PER_REQUEST) {
				break;
			}
			if (!is_array($entry)) {
				continue;
			}
			$name = $entry['name'] ?? null;
			$category = $entry['category'] ?? 'default';
			$duration = $entry['duration_ms'] ?? null;
			if (!is_string($name) || '' === trim($name) || !is_numeric($duration)) {
				continue;
			}
			$durationFloat = (float) $duration;
			if (!is_finite($durationFloat) || $durationFloat < 0.0) {
				continue;
			}
			$normalized[] = [
				'name' => substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name) ?? '', 0, 128),
				'category' => is_string($category) && '' !== trim($category) ? substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $category) ?? '', 0, 64) : 'default',
				'duration_ms' => round($durationFloat, 3),
			];
		}

		$existing[] = [
			'path' => substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $path) ?? '', 0, 256),
			'context' => is_string($context) && '' !== trim($context) ? substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $context) ?? '', 0, 256) : null,
			'timings' => $normalized,
		];
		$data['remote_timings'] = $existing;
		$this->data = $data;
	}

	/** @return array{duration_ms:float,cached:bool,count:int}|null */
	public function getPluginBootMetrics(): ?array
	{
		$boot = $this->currentData()['plugin_boot'] ?? null;
		if (!is_array($boot)) {
			return null;
		}

		return [
			'duration_ms' => is_numeric($boot['duration_ms'] ?? null) ? (float) $boot['duration_ms'] : 0.0,
			'cached' => (bool) ($boot['cached'] ?? false),
			'count' => is_int($boot['count'] ?? null) ? $boot['count'] : 0,
		];
	}

	/** @return list<array{path:string,context:?string,timings:list<array{name:string,category:string,duration_ms:float}>}> */
	public function getRemoteTimings(): array
	{
		$timings = $this->currentData()['remote_timings'] ?? [];

		return array_values(is_array($timings) ? $timings : []);
	}

	public function isAsyncUsed(): bool
	{
		return (bool) ($this->currentData()['async_used'] ?? false);
	}

	public function isDomDocumentReused(): bool
	{
		return (bool) ($this->currentData()['dom_document_reused'] ?? false);
	}

	public function isResponsePathUsed(): bool
	{
		return (bool) ($this->currentData()['response_path_used'] ?? false);
	}

	/** @return array{mode:string,content_type:string,status:int} */
	public function getResponse(): array
	{
		$response = $this->currentData()['response'] ?? null;
		if (!is_array($response)) {
			return ['mode' => 'not collected', 'content_type' => 'unknown', 'status' => 0];
		}

		return [
			'mode' => is_string($response['mode'] ?? null) ? $response['mode'] : 'not collected',
			'content_type' => is_string($response['content_type'] ?? null) ? $response['content_type'] : 'unknown',
			'status' => is_int($response['status'] ?? null) ? $response['status'] : 0,
		];
	}

	/** @return list<array{tasks:int,work_ms:float,wait_ms:float,failures:int}> */
	public function getFiberGroups(): array
	{
		$groups = $this->currentData()['fiber_groups'] ?? [];

		return array_values(is_array($groups) ? $groups : []);
	}

	public function getFiberGroupCount(): int
	{
		return count($this->getFiberGroups());
	}

	public function getFailureCount(): int
	{
		return array_sum(array_column($this->getFiberGroups(), 'failures'));
	}

	public function getHttpRequestCount(): int
	{
		return (int) ($this->currentData()['http_requests'] ?? 0);
	}

	/** @return list<array{method:string,url:string,status:?int,duration_ms:float,failed:bool}> */
	public function getAsyncRequests(): array
	{
		$requests = $this->currentData()['async_requests'] ?? [];

		return array_values(is_array($requests) ? $requests : []);
	}

	/** @return list<array{method:string,url:string,status:?int,duration_ms:float,failed:bool}> */
	public function getApiSubrequests(): array
	{
		$requests = $this->currentData()['api_subrequests'] ?? [];

		return array_values(is_array($requests) ? $requests : []);
	}

	/** @return list<array{format:string,fragments:int}> */
	public function getCompositions(): array
	{
		$compositions = $this->currentData()['compositions'] ?? [];

		return array_values(is_array($compositions) ? $compositions : []);
	}

	public function getFragmentCount(): int
	{
		return array_sum(array_column($this->getCompositions(), 'fragments'));
	}

	public function getRenderedFragmentCacheHits(): int
	{
		return (int) ($this->currentData()['render_cache_hits'] ?? 0);
	}

	public function getRenderedFragmentCacheMisses(): int
	{
		return (int) ($this->currentData()['render_cache_misses'] ?? 0);
	}

	public function getTotalWorkTimeMs(): float
	{
		return array_sum(array_column($this->getFiberGroups(), 'work_ms'));
	}

	public function getTotalWaitTimeMs(): float
	{
		return array_sum(array_column($this->getFiberGroups(), 'wait_ms'));
	}

	/** @return array<string,mixed> */
	private function currentData(): array
	{
		return is_array($this->data) ? $this->data : [];
	}

	/** @param array<array-key,mixed> $query
	 * @return array{method:string,url:string,status:?int,duration_ms:float,failed:bool}
	 */
	private function requestRecord(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query): array
	{
		return [
			'method' => strtoupper($method),
			'url' => $this->sanitizeUrl($url, $query),
			'status' => $status,
			'duration_ms' => round(max(0.0, $durationMs), 2),
			'failed' => $failed,
		];
	}

	/** @param array<array-key,mixed> $query */
	private function sanitizeUrl(string $url, array $query): string
	{
		$parsed = Uri::parse($url);
		if (null === $parsed) {
			return '[invalid URL]';
		}

		$sanitized = '';
		if (null !== $parsed->getScheme()) {
			$sanitized .= strtolower($parsed->getScheme()).'://';
		}
		if (null !== $parsed->getHost()) {
			$sanitized .= $parsed->getHost();
		}
		if (null !== $parsed->getPort()) {
			$sanitized .= ':'.$parsed->getPort();
		}

		$path = $parsed->getPath();
		$path = preg_replace('#(/api/public/(?:assets/|sites/[^/?]+/assets/))[^/?]+(?=/|$)#i', '$1[redacted]', $path) ?? $path;
		$sanitized .= $path;

		$queryString = $parsed->getRawQuery() ?? '';
		if ([] !== $query) {
			$additionalQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
			if ('' !== $additionalQuery) {
				$queryString .= ('' === $queryString ? '' : '&').$additionalQuery;
			}
		}

		if ('' !== $queryString) {
			$sanitized .= '?'.$this->redactQuery($queryString);
		}

		return $sanitized;
	}

	private function redactQuery(string $query): string
	{
		return implode('&', array_map(static function (string $pair): string {
			[$key, $value] = array_pad(explode('=', $pair, 2), 2, null);
			$keyStr = (string) $key;
			$splitComponents = preg_split('/[^a-zA-Z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', urldecode($keyStr));
			$components = false !== $splitComponents ? $splitComponents : [];
			$sensitive = [] !== array_intersect(array_map('strtolower', $components), self::SENSITIVE_QUERY_COMPONENTS);
			if (null === $value || !$sensitive) {
				return $pair;
			}

			return $key.'=%5Bredacted%5D';
		}, explode('&', $query)));
	}
}
