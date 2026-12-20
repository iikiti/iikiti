<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;

final readonly class ShippingCarriersPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public const string GROUP = 'E-Commerce Shipping Carriers';

	public const string TRIGGER_LABEL_PURCHASED = 'ecommerce.shipping.label_purchased';
	public const string TRIGGER_LABEL_VOIDED = 'ecommerce.shipping.label_voided';
	public const string TRIGGER_TRACKING_UPDATED = 'ecommerce.shipping.tracking_updated';
	public const string TRIGGER_DELIVERED = 'ecommerce.shipping.delivered';
	public const string TRIGGER_EXCEPTION = 'ecommerce.shipping.exception';

	public const string ACTION_REFRESH_TRACKING = 'ecommerce.shipping.refresh_tracking';

	public function __construct(
		private RefreshTrackingActionHandler $refreshHandler,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		$base = [
			new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
			new PipelineSocketDefinition('shipment_id', 'Shipment ID', 'output', 'number'),
			new PipelineSocketDefinition('carrier_code', 'Carrier Code', 'output', 'string'),
		];

		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_LABEL_PURCHASED,
				label: 'Shipping Label Purchased',
				pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a live carrier shipping label is purchased and stored.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$base, new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'), new PipelineSocketDefinition('label_id', 'Label ID', 'output', 'number')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_LABEL_VOIDED,
				label: 'Shipping Label Voided',
				pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a shipping label is voided with the carrier.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$base, new PipelineSocketDefinition('label_id', 'Label ID', 'output', 'number')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_TRACKING_UPDATED,
				label: 'Shipment Tracking Updated',
				pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a tracking event is ingested for a shipment.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$base, new PipelineSocketDefinition('status', 'Status', 'output', 'string')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_DELIVERED,
				label: 'Shipment Delivered',
				pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a carrier confirms delivery of a shipment.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$base, new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_EXCEPTION,
				label: 'Shipment Exception',
				pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a carrier reports a delivery exception.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$base, new PipelineSocketDefinition('status', 'Status', 'output', 'string')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_REFRESH_TRACKING,
				label: 'Refresh Shipment Tracking',
				pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Requests a tracking refresh for a shipment.',
				inputSockets: [
					new PipelineSocketDefinition('shipment_id', 'Shipment ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('shipment_id', 'Shipment ID', 'output', 'number'),
					new PipelineSocketDefinition('requested', 'Requested', 'output', 'boolean'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_REFRESH_TRACKING => $this->refreshHandler,
			default => null,
		};
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['ecommerce_shipping_carrier', 'ecommerce_shipping_label'], true);
	}

	/**
	 * @return array{label: string, path: string}
	 */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return ['label' => 'Open Live Shipping Carriers', 'path' => '/ecommerce/shipping-carriers'];
	}
}
