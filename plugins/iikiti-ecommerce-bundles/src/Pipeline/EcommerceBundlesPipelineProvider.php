<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;

final readonly class EcommerceBundlesPipelineProvider implements PipelineTriggerProviderInterface, PipelineContextLinkProviderInterface
{
	public const string GROUP = 'E-Commerce Bundles & Merchandising';
	public const string TRIGGER_ORDER_KITTED = 'ecommerce.bundle.order_kitted';
	public const string TRIGGER_UPSELL_ACCEPTED = 'ecommerce.upsell.accepted';

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_ORDER_KITTED,
				label: 'Bundle Order Kitted',
				pluginSlug: EcommerceBundlesBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires after component inventory is reserved for a bundle line in a placed order.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_item_id', 'Order Item ID', 'output', 'number'),
					new PipelineSocketDefinition('bundle_id', 'Bundle ID', 'output', 'number'),
					new PipelineSocketDefinition('bundle_quantity', 'Bundle Quantity', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_UPSELL_ACCEPTED,
				label: 'Upsell Offer Accepted',
				pluginSlug: EcommerceBundlesBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a customer accepts a cross-sell or upsell offer (never emits raw offer tokens).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('rule_id', 'Rule ID', 'output', 'number'),
					new PipelineSocketDefinition('placement', 'Placement', 'output', 'string'),
					new PipelineSocketDefinition('target_variant_id', 'Target Variant ID', 'output', 'number'),
					new PipelineSocketDefinition('mode', 'Fulfillment Mode', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['ecommerce_bundle', 'ecommerce_merchandising_rule'], true);
	}

	/**
	 * @return array{label: string, path: string}
	 */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return match ($contextType) {
			'ecommerce_merchandising_rule' => ['label' => 'Open Merchandising Rules', 'path' => '/ecommerce/bundles?tab=rules'],
			default => ['label' => 'Open Product Bundles', 'path' => '/ecommerce/bundles?tab=bundles'],
		};
	}
}
