<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;

final class BopisPipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public const string GROUP = 'E-Commerce BOPIS & POS';

	public const string TRIGGER_PICKUP_READY = 'bopis.pickup_ready';
	public const string TRIGGER_PICKUP_COMPLETED = 'bopis.pickup_completed';
	public const string TRIGGER_PICKUP_EXPIRED = 'bopis.pickup_expired';
	public const string TRIGGER_POS_ORDER_COMPLETED = 'pos.order_completed';

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_PICKUP_READY,
				label: 'BOPIS Pickup Ready',
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an in-store pickup order is marked ready for pickup (never emits pickup codes or hashes).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('pickup_order_id', 'Pickup Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_number', 'Order Number', 'output', 'string'),
					new PipelineSocketDefinition('business_location_id', 'Location ID', 'output', 'number'),
					new PipelineSocketDefinition('expires_at', 'Expires At', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_PICKUP_COMPLETED,
				label: 'BOPIS Pickup Completed',
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an in-store pickup order has been handed over to the customer.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('pickup_order_id', 'Pickup Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_number', 'Order Number', 'output', 'string'),
					new PipelineSocketDefinition('business_location_id', 'Location ID', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_PICKUP_EXPIRED,
				label: 'BOPIS Pickup Expired',
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an unclaimed pickup hold expires and warehouse stock is released.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('pickup_order_id', 'Pickup Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_number', 'Order Number', 'output', 'string'),
					new PipelineSocketDefinition('business_location_id', 'Location ID', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_POS_ORDER_COMPLETED,
				label: 'POS Order Completed',
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a tablet POS order is paid and finalized.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_number', 'Order Number', 'output', 'string'),
					new PipelineSocketDefinition('business_location_id', 'Location ID', 'output', 'number'),
					new PipelineSocketDefinition('pos_session_id', 'POS Session ID', 'output', 'number'),
					new PipelineSocketDefinition('tender_type', 'Tender Type', 'output', 'string'),
					new PipelineSocketDefinition('amount_minor', 'Amount Minor', 'output', 'number'),
					new PipelineSocketDefinition('currency_code', 'Currency Code', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}
}
