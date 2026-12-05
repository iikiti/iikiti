<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Otel;

use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Telemetry\PluginMetricDefinition;
use iikiti\CMS\Telemetry\PluginMetricProviderInterface;
use iikiti\CMS\Telemetry\PluginMetricType;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Single owner of core and plugin-declared OTel instrument definitions, units, and allowlists.
 */
final class Instruments
{
	public const array CORE_CATALOGUE = [
		'http.server.request.duration' => ['type' => 'histogram', 'unit' => 's', 'attributes' => ['http.request.method', 'http.route', 'http.response.status_code', 'iikiti.site_id']],
		'iikiti.business_api.request.duration' => ['type' => 'histogram', 'unit' => 's', 'attributes' => ['http.request.method', 'iikiti.api.route', 'http.response.status_code', 'error.type']],
		'iikiti.fiber.http.request.duration' => ['type' => 'histogram', 'unit' => 's', 'attributes' => ['http.request.method', 'iikiti.http.target', 'http.response.status_code']],
		'iikiti.fiber.group.saturation' => ['type' => 'histogram', 'unit' => '1', 'attributes' => []],
		'iikiti.fiber.group.work.duration' => ['type' => 'histogram', 'unit' => 's', 'attributes' => []],
		'iikiti.fiber.group.wait.duration' => ['type' => 'histogram', 'unit' => 's', 'attributes' => []],
		'iikiti.fiber.task.failures' => ['type' => 'counter', 'unit' => '{task}', 'attributes' => []],
		'iikiti.cache.lookups' => ['type' => 'counter', 'unit' => '{lookup}', 'attributes' => ['iikiti.cache.name', 'iikiti.cache.result']],
		'iikiti.response.compositions' => ['type' => 'counter', 'unit' => '{composition}', 'attributes' => ['iikiti.composition.format']],
		'iikiti.response.composition.fragments' => ['type' => 'histogram', 'unit' => '{fragment}', 'attributes' => ['iikiti.composition.format']],
		'iikiti.firewall.evaluations' => ['type' => 'counter', 'unit' => '{evaluation}', 'attributes' => ['iikiti.firewall.result', 'iikiti.firewall.reason', 'iikiti.site_id']],
		'messaging.queue.depth' => ['type' => 'gauge', 'unit' => '{message}', 'attributes' => ['messaging.destination.name']],
		'iikiti.messenger.messages' => ['type' => 'counter', 'unit' => '{message}', 'attributes' => ['messaging.destination.name', 'outcome']],
		'iikiti.messenger.handling.duration' => ['type' => 'histogram', 'unit' => 's', 'attributes' => ['messaging.destination.name', 'outcome']],
	];

	private ?MeterInterface $meter = null;

	/** @var array<string,PluginMetricDefinition> keyed by "slug:name" */
	private array $pluginDefinitions = [];

	/** @var array<string,CounterInterface|HistogramInterface> */
	private array $pluginInstruments = [];

	private ?HistogramInterface $httpServerDuration = null;
	private ?HistogramInterface $businessApiDuration = null;
	private ?HistogramInterface $fiberHttpDuration = null;
	private ?HistogramInterface $fiberSaturation = null;
	private ?HistogramInterface $fiberWorkDuration = null;
	private ?HistogramInterface $fiberWaitDuration = null;
	private ?CounterInterface $fiberFailures = null;
	private ?CounterInterface $cacheLookups = null;
	private ?CounterInterface $compositions = null;
	private ?HistogramInterface $compositionFragments = null;
	private ?CounterInterface $firewallEvaluations = null;
	private ?GaugeInterface $queueDepth = null;
	private ?CounterInterface $messengerMessages = null;
	private ?HistogramInterface $messengerHandlingDuration = null;

	/** @param iterable<PluginMetricProviderInterface> $pluginMetricProviders */
	public function __construct(
		private readonly MeterProviderFactory $providerFactory,
		#[AutowireIterator('iikiti.telemetry.metric_provider')]
		iterable $pluginMetricProviders = [],
		private readonly ?PluginRegistry $pluginRegistry = null,
	) {
		$perPluginCount = [];
		foreach ($pluginMetricProviders as $provider) {
			foreach ($provider->getMetricDefinitions() as $def) {
				if (null !== $this->pluginRegistry && !$this->pluginRegistry->has($def->pluginSlug)) {
					continue;
				}
				$key = $def->pluginSlug.':'.$def->name;
				if (isset($this->pluginDefinitions[$key])) {
					continue;
				}
				$count = $perPluginCount[$def->pluginSlug] ?? 0;
				if ($count >= PluginMetricDefinition::MAX_METRICS_PER_PLUGIN) {
					continue;
				}
				$perPluginCount[$def->pluginSlug] = $count + 1;
				$this->pluginDefinitions[$key] = $def;
			}
		}
	}

	/** @return list<array{name:string,type:string,unit:string,attributes:list<string>,plugin?:string}> */
	public function getCatalogueMetadata(): array
	{
		$items = [];
		foreach (self::CORE_CATALOGUE as $name => $meta) {
			$items[] = [
				'name' => $name,
				'type' => $meta['type'],
				'unit' => $meta['unit'],
				'attributes' => $meta['attributes'],
			];
		}
		foreach ($this->pluginDefinitions as $def) {
			$items[] = [
				'name' => $def->getFullInstrumentName(),
				'type' => $def->type->value,
				'unit' => $def->unit,
				'attributes' => $def->allowedAttributes,
				'plugin' => $def->pluginSlug,
			];
		}

		return $items;
	}

	public function getPluginDefinition(string $pluginSlug, string $metric): ?PluginMetricDefinition
	{
		return $this->pluginDefinitions[$pluginSlug.':'.$metric] ?? null;
	}

	public function getPluginCounter(string $pluginSlug, string $metric): ?CounterInterface
	{
		$def = $this->getPluginDefinition($pluginSlug, $metric);
		if (null === $def || PluginMetricType::Counter !== $def->type) {
			return null;
		}
		$key = $pluginSlug.':'.$metric;
		$instrument = $this->pluginInstruments[$key] ??= $this->meter()->createCounter(
			$def->getFullInstrumentName(),
			$def->unit,
			$def->description,
		);

		return $instrument instanceof CounterInterface ? $instrument : null;
	}

	public function getPluginHistogram(string $pluginSlug, string $metric): ?HistogramInterface
	{
		$def = $this->getPluginDefinition($pluginSlug, $metric);
		if (null === $def || PluginMetricType::Histogram !== $def->type) {
			return null;
		}
		$key = $pluginSlug.':'.$metric;
		$advisory = null !== $def->histogramBuckets ? ['ExplicitBucketBoundaries' => $def->histogramBuckets] : [];
		$instrument = $this->pluginInstruments[$key] ??= $this->meter()->createHistogram(
			$def->getFullInstrumentName(),
			$def->unit,
			$def->description,
			$advisory,
		);

		return $instrument instanceof HistogramInterface ? $instrument : null;
	}

	public function httpServerDuration(): HistogramInterface
	{
		return $this->httpServerDuration ??= $this->meter()->createHistogram(
			'http.server.request.duration',
			's',
			'Duration of HTTP server requests',
			['ExplicitBucketBoundaries' => [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0]],
		);
	}

	public function businessApiDuration(): HistogramInterface
	{
		return $this->businessApiDuration ??= $this->meter()->createHistogram(
			'iikiti.business_api.request.duration',
			's',
			'Duration of consumer-to-API subrequests',
			['ExplicitBucketBoundaries' => [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0]],
		);
	}

	public function fiberHttpDuration(): HistogramInterface
	{
		return $this->fiberHttpDuration ??= $this->meter()->createHistogram(
			'iikiti.fiber.http.request.duration',
			's',
			'Duration of Fiber-multiplexed outbound HTTP requests',
			['ExplicitBucketBoundaries' => [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0]],
		);
	}

	public function fiberSaturation(): HistogramInterface
	{
		return $this->fiberSaturation ??= $this->meter()->createHistogram(
			'iikiti.fiber.group.saturation',
			'1',
			'Fiber task group saturation ratio (tasks / capacity)',
			['ExplicitBucketBoundaries' => [0.25, 0.5, 0.75, 0.9, 1.0]],
		);
	}

	public function fiberWorkDuration(): HistogramInterface
	{
		return $this->fiberWorkDuration ??= $this->meter()->createHistogram('iikiti.fiber.group.work.duration', 's', 'Local CPU work time inside Fiber groups');
	}

	public function fiberWaitDuration(): HistogramInterface
	{
		return $this->fiberWaitDuration ??= $this->meter()->createHistogram('iikiti.fiber.group.wait.duration', 's', 'Network wait time inside Fiber groups');
	}

	public function fiberFailures(): CounterInterface
	{
		return $this->fiberFailures ??= $this->meter()->createCounter('iikiti.fiber.task.failures', '{task}', 'Failed tasks across Fiber groups');
	}

	public function cacheLookups(): CounterInterface
	{
		return $this->cacheLookups ??= $this->meter()->createCounter('iikiti.cache.lookups', '{lookup}', 'Cache hits and misses');
	}

	public function compositions(): CounterInterface
	{
		return $this->compositions ??= $this->meter()->createCounter('iikiti.response.compositions', '{composition}', 'Composed controller/template responses');
	}

	public function compositionFragments(): HistogramInterface
	{
		return $this->compositionFragments ??= $this->meter()->createHistogram(
			'iikiti.response.composition.fragments',
			'{fragment}',
			'Fragment count per composed response',
			['ExplicitBucketBoundaries' => [1.0, 2.0, 4.0, 8.0, 16.0, 32.0, 64.0]],
		);
	}

	public function firewallEvaluations(): CounterInterface
	{
		return $this->firewallEvaluations ??= $this->meter()->createCounter('iikiti.firewall.evaluations', '{evaluation}', 'Firewall evaluations by result and reason');
	}

	public function queueDepth(): GaugeInterface
	{
		return $this->queueDepth ??= $this->meter()->createGauge('messaging.queue.depth', '{message}', 'Current Messenger transport queue depth');
	}

	public function messengerMessages(): CounterInterface
	{
		return $this->messengerMessages ??= $this->meter()->createCounter('iikiti.messenger.messages', '{message}', 'Messenger messages processed by outcome');
	}

	public function messengerHandlingDuration(): HistogramInterface
	{
		return $this->messengerHandlingDuration ??= $this->meter()->createHistogram('iikiti.messenger.handling.duration', 's', 'Messenger message handling duration');
	}

	private function meter(): MeterInterface
	{
		return $this->meter ??= $this->providerFactory->getProvider()->getMeter('iikiti.telemetry', '1.0.0');
	}
}
