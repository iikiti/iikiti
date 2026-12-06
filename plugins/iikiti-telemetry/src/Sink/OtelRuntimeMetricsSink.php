<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Sink;

use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Telemetry\RuntimeMetricsSinkInterface;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Routing\ApiRouteNameResolver;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\TelemetryGate;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Exports runtime metrics to OpenTelemetry when TelemetryGate is enabled.
 */
final class OtelRuntimeMetricsSink implements RuntimeMetricsSinkInterface
{
	private readonly ?string $internalApiHost;

	public function __construct(
		private readonly TelemetryGate $gate,
		private readonly Instruments $instruments,
		private readonly AttributeSanitizer $sanitizer,
		private readonly ?ApiRouteNameResolver $routeResolver = null,
		#[Autowire('%env(default:telemetry_default_empty:INTERNAL_API_BASE_URL)%')]
		string $internalApiBaseUrl = '',
	) {
		$host = '' !== $internalApiBaseUrl ? UriHelper::extractNormalizedHost($internalApiBaseUrl, stripIpv6Brackets: false) : null;
		$this->internalApiHost = is_string($host) && '' !== $host ? strtolower($host) : null;
	}

	public function recordHttpRequest(): void
	{
		// Covered by HttpServerMetricsListener (full server duration).
	}

	public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$host = UriHelper::extractNormalizedHost($url, stripIpv6Brackets: false);
		$target = (is_string($host) && null !== $this->internalApiHost && strtolower($host) === $this->internalApiHost) ?
			'internal' :
			'external';

		$attrs = [
			'http.request.method' => $this->sanitizer->normalizeHttpMethod($method),
			'iikiti.http.target' => $target,
		];
		if (null !== $status) {
			$attrs['http.response.status_code'] = $status;
		}

		$this->instruments->fiberHttpDuration()->record(max(0.0, $durationMs) / 1000.0, $attrs);
	}

	public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$normalizedMethod = $this->sanitizer->normalizeHttpMethod($method);
		$routeName = $this->routeResolver?->resolve($normalizedMethod, $url) ?? 'other';

		$attrs = [
			'http.request.method' => $normalizedMethod,
			'iikiti.api.route' => $routeName,
		];
		if (null !== $status) {
			$attrs['http.response.status_code'] = $status;
		}
		if ($failed) {
			$attrs['error.type'] = null !== $status ? (string) $status : 'transport_error';
		}

		$this->instruments->businessApiDuration()->record(max(0.0, $durationMs) / 1000.0, $attrs);
	}

	public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$safeCapacity = max(1, $capacity);
		$this->instruments->fiberSaturation()->record(min(1.0, max(0.0, $taskCount / $safeCapacity)));
		$this->instruments->fiberWorkDuration()->record(max(0.0, $workTimeMs) / 1000.0);
		$this->instruments->fiberWaitDuration()->record(max(0.0, $waitTimeMs) / 1000.0);
		if ($failures > 0) {
			$this->instruments->fiberFailures()->add($failures);
		}
	}

	public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$formatValue = $format instanceof ResponseFragmentFormat ? $format->value : $format;
		$attrs = $this->sanitizer->sanitizeAttributes(
			['iikiti.composition.format' => $formatValue],
			['iikiti.composition.format'],
		);

		$this->instruments->compositions()->add(1, $attrs);
		$this->instruments->compositionFragments()->record(max(0, $fragmentCount), $attrs);
	}

	public function recordCacheLookup(string $cache, bool $hit): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		if (!in_array($cache, ['rendered_fragments', 'database_query'], true)) {
			return;
		}

		$this->instruments->cacheLookups()->add(1, [
			'iikiti.cache.name' => $cache,
			'iikiti.cache.result' => $hit ? 'hit' : 'miss',
		]);
	}

	public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$def = $this->instruments->getPluginDefinition($pluginSlug, $metric);
		$counter = $this->instruments->getPluginCounter($pluginSlug, $metric);
		if (null === $def || null === $counter) {
			return;
		}

		$counter->add($value, $this->sanitizer->sanitizeAttributes($attributes, $def->allowedAttributes));
	}

	public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$def = $this->instruments->getPluginDefinition($pluginSlug, $metric);
		$histogram = $this->instruments->getPluginHistogram($pluginSlug, $metric);
		if (null === $def || null === $histogram) {
			return;
		}

		$histogram->record($value, $this->sanitizer->sanitizeAttributes($attributes, $def->allowedAttributes));
	}
}
