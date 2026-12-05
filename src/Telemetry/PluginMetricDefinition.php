<?php

declare(strict_types=1);

namespace iikiti\CMS\Telemetry;

use iikiti\CMS\Plugin\PluginManifest;

/**
 * Validated declaration of a plugin-contributed runtime metric.
 *
 * Enforces low-cardinality naming and attribute-count bounds at construction time.
 */
final readonly class PluginMetricDefinition
{
	public const string NAME_PATTERN = '/^[a-z][a-z0-9_]{0,47}$/';
	public const string ATTRIBUTE_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';
	public const int MAX_METRICS_PER_PLUGIN = 16;
	public const int MAX_ALLOWED_ATTRIBUTES = 4;

	/**
	 * @param list<string>     $allowedAttributes
	 * @param list<float>|null $histogramBuckets
	 */
	public function __construct(
		public string $pluginSlug,
		public string $name,
		public PluginMetricType $type,
		public string $unit = '',
		public string $description = '',
		public array $allowedAttributes = [],
		public ?array $histogramBuckets = null,
	) {
		if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $this->pluginSlug)) {
			throw new \InvalidArgumentException(sprintf('Invalid plugin slug "%s" for metric definition.', $this->pluginSlug));
		}

		if (1 !== preg_match(self::NAME_PATTERN, $this->name)) {
			throw new \InvalidArgumentException(sprintf('Invalid metric name "%s"; expected %s.', $this->name, self::NAME_PATTERN));
		}

		if (count($this->allowedAttributes) > self::MAX_ALLOWED_ATTRIBUTES) {
			throw new \InvalidArgumentException(sprintf('Plugin metric "%s" exceeds max %d allowed attributes.', $this->name, self::MAX_ALLOWED_ATTRIBUTES));
		}

		foreach ($this->allowedAttributes as $attribute) {
			if (1 !== preg_match(self::ATTRIBUTE_KEY_PATTERN, $attribute)) {
				throw new \InvalidArgumentException(sprintf('Invalid attribute key "%s" on metric "%s".', $attribute, $this->name));
			}
		}
	}

	public function getFullInstrumentName(): string
	{
		return sprintf('iikiti.plugin.%s.%s', $this->pluginSlug, $this->name);
	}
}
