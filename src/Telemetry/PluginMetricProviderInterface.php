<?php

declare(strict_types=1);

namespace iikiti\CMS\Telemetry;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by plugins to declare bounded runtime metrics exported via RuntimeMetrics.
 */
#[AutoconfigureTag('iikiti.telemetry.metric_provider')]
interface PluginMetricProviderInterface
{
	/** @return list<PluginMetricDefinition> */
	public function getMetricDefinitions(): array;
}
