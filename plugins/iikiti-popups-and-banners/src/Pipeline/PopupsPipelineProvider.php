<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Pipeline;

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
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;

final class PopupsPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	/** @return list<PipelineTriggerDescriptor> */
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'popups.displayed',
				label: 'Popup / Banner Displayed',
				group: 'Popups & Banners',
				executionModes: [PipelineExecutionMode::FRONTEND, PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('campaignId', 'Campaign ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('slug', 'Campaign Slug', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('type', 'Popup Type', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('placement', 'Placement', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('variantKey', 'Variant Key', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('siteId', 'Site ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('urlPath', 'URL Path', 'output', 'core.string', maxConnections: null),
				],
				pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'popups.dismissed',
				label: 'Popup / Banner Dismissed',
				group: 'Popups & Banners',
				executionModes: [PipelineExecutionMode::FRONTEND, PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('campaignId', 'Campaign ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('slug', 'Campaign Slug', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('type', 'Popup Type', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('reason', 'Dismiss Reason', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('siteId', 'Site ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('urlPath', 'URL Path', 'output', 'core.string', maxConnections: null),
				],
				pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'popups.converted',
				label: 'Popup / Banner Converted',
				group: 'Popups & Banners',
				executionModes: [PipelineExecutionMode::FRONTEND, PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('campaignId', 'Campaign ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('slug', 'Campaign Slug', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('type', 'Popup Type', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('goalKey', 'Goal Key', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('variantKey', 'Variant Key', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('siteId', 'Site ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('urlPath', 'URL Path', 'output', 'core.string', maxConnections: null),
				],
				pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
		];
	}

	/** @return list<PipelineActionDescriptor> */
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'popups.show',
				label: 'Show Popup / Banner',
				kind: PipelineNodeKind::ACTION,
				group: 'Popups & Banners',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('campaignSlug', 'Campaign Slug', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('shown', 'Shown', 'output', 'core.boolean', maxConnections: null),
					new PipelineSocketDefinition('reason', 'Reason', 'output', 'core.string', maxConnections: null),
				],
				pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
			),
			new PipelineActionDescriptor(
				key: 'popups.dismiss',
				label: 'Dismiss Popup / Banner',
				kind: PipelineNodeKind::ACTION,
				group: 'Popups & Banners',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('campaignSlug', 'Campaign Slug', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('dismissed', 'Dismissed', 'output', 'core.boolean', maxConnections: null),
				],
				pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
			),
			new PipelineActionDescriptor(
				key: 'popups.track_conversion',
				label: 'Track Popup Conversion',
				kind: PipelineNodeKind::ACTION,
				group: 'Popups & Banners',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('campaignSlug', 'Campaign Slug', 'input', 'core.string'),
					new PipelineSocketDefinition('goalKey', 'Goal Key', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('tracked', 'Tracked', 'output', 'core.boolean', maxConnections: null),
				],
				pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
				requiredConsentCategories: ['analytics'],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		// Front-end actions execute in popups-runtime.ts, never on the server.
		return null;
	}

	public function supports(string $contextType): bool
	{
		return 'popup_campaign' === $contextType || 'popups' === $contextType;
	}

	/** @return array{label: string, path: string}|null */
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if (!$this->supports($contextType)) {
			return null;
		}

		return [
			'label' => 'Edit Trigger Pipeline',
			'path' => '#/pipelines',
		];
	}
}
