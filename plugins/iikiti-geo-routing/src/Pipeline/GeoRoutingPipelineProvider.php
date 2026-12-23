<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;

final class GeoRoutingPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	/** @return list<PipelineTriggerDescriptor> */
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'geo.routing_matched',
				label: 'Geo-Routing Rule Matched',
				group: 'GeoIP & Routing',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('siteId', 'Site ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('ruleId', 'Rule ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('actionType', 'Action Type', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('country', 'Country Code', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('region', 'Region Code', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('continent', 'Continent Code', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('urlPath', 'URL Path', 'output', 'core.string', maxConnections: null),
				],
				pluginSlug: GeoRoutingBundle::PLUGIN_SLUG,
				accessPolicy: PipelineAccessPolicy::AUTHENTICATED,
			),
		];
	}

	/** @return list<PipelineActionDescriptor> */
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'geo.check_country',
				label: 'Check Visitor Country / Region',
				kind: PipelineNodeKind::ACTION,
				group: 'GeoIP & Routing',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('country', 'Country Code', 'input', 'core.string'),
					new PipelineSocketDefinition('countries', 'Allowed Countries (CSV)', 'input', 'core.string'),
					new PipelineSocketDefinition('isEuOnly', 'EU Only', 'input', 'core.boolean'),
				],
				outputSockets: [
					new PipelineSocketDefinition('matched', 'Matched', 'output', 'core.boolean', maxConnections: null),
				],
				pluginSlug: GeoRoutingBundle::PLUGIN_SLUG,
			),
		];
	}

	public function __construct(
		private readonly CheckCountryActionHandler $checkCountryHandler = new CheckCountryActionHandler(),
	) {
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return 'geo.check_country' === $actionKey ? $this->checkCountryHandler : null;
	}

	public function supports(string $contextType): bool
	{
		return 'geo_routing' === $contextType || 'geo_routing_rule' === $contextType;
	}

	/** @return array{label: string, path: string}|null */
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if (!$this->supports($contextType)) {
			return null;
		}

		return [
			'label' => 'Edit Geo-Routing Pipelines',
			'path' => '#/pipelines',
		];
	}
}
