<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Analytics;

/**
 * Immutable DTO describing an expected analytics event and its custom
 * dimensions/metrics/parameters that should exist in GA4 and/or GTM.
 */
final readonly class AnalyticsDefinitionRequirement
{
	/**
	 * @param list<array{name: string, displayName: string, scope: string, kind: 'dimension'|'metric', unit?: string, description?: string}> $parameters
	 */
	public function __construct(
		public string $eventName,
		public string $displayName,
		public string $source,
		public array $parameters = [],
		public ?string $description = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'eventName' => $this->eventName,
			'displayName' => $this->displayName,
			'source' => $this->source,
			'description' => $this->description,
			'parameters' => $this->parameters,
		];
	}
}
