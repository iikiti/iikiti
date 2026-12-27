<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;

final readonly class LoyaltyPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public const string GROUP = 'E-Commerce Loyalty & VIP Tiers';

	public const string TRIGGER_POINTS_EARNED = 'ecommerce.loyalty.points_earned';
	public const string TRIGGER_POINTS_REDEEMED = 'ecommerce.loyalty.points_redeemed';
	public const string TRIGGER_POINTS_EXPIRED = 'ecommerce.loyalty.points_expired';
	public const string TRIGGER_POINTS_EXPIRING_SOON = 'ecommerce.loyalty.points_expiring_soon';
	public const string TRIGGER_TIER_CHANGED = 'ecommerce.loyalty.tier_changed';

	public const string ACTION_AWARD_POINTS = 'ecommerce.loyalty.award_points';
	public const string ACTION_ADJUST_POINTS = 'ecommerce.loyalty.adjust_points';

	public function __construct(
		private AwardLoyaltyPointsActionHandler $awardHandler,
		private AdjustLoyaltyPointsActionHandler $adjustHandler,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_POINTS_EARNED,
				label: 'Loyalty Points Earned',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a customer earns loyalty points.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('points', 'Points', 'output', 'number'),
					new PipelineSocketDefinition('balance_after', 'Balance After', 'output', 'number'),
					new PipelineSocketDefinition('reason', 'Reason', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_POINTS_REDEEMED,
				label: 'Loyalty Points Redeemed',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a customer redeems loyalty points at checkout.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('points', 'Points', 'output', 'number'),
					new PipelineSocketDefinition('balance_after', 'Balance After', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_POINTS_EXPIRED,
				label: 'Loyalty Points Expired',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when unused loyalty point lots expire.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('points_expired', 'Points Expired', 'output', 'number'),
					new PipelineSocketDefinition('balance_after', 'Balance After', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_POINTS_EXPIRING_SOON,
				label: 'Loyalty Points Expiring Soon',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires once per lot entering the site expiry warning window.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('points_expiring', 'Points Expiring', 'output', 'number'),
					new PipelineSocketDefinition('earliest_expires_at', 'Earliest Expires At', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_TIER_CHANGED,
				label: 'Loyalty VIP Tier Changed',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a customer upgrades or downgrades VIP tier.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('from_tier_id', 'From Tier ID', 'output', 'number'),
					new PipelineSocketDefinition('to_tier_id', 'To Tier ID', 'output', 'number'),
					new PipelineSocketDefinition('to_tier_slug', 'To Tier Slug', 'output', 'string'),
					new PipelineSocketDefinition('qualifying_value', 'Qualifying Value', 'output', 'number'),
					new PipelineSocketDefinition('reason', 'Reason', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_AWARD_POINTS,
				label: 'Award Loyalty Points',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Credits positive loyalty points to a customer account.',
				inputSockets: [
					new PipelineSocketDefinition('user_id', 'User ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('points', 'Points', 'input', 'number', required: true),
					new PipelineSocketDefinition('reason', 'Reason', 'input', 'string', required: false),
					new PipelineSocketDefinition('qualifying', 'Counts Toward VIP Tier', 'input', 'boolean', required: false),
				],
				outputSockets: [
					new PipelineSocketDefinition('ledger_id', 'Ledger ID', 'output', 'number'),
					new PipelineSocketDefinition('balance_after', 'Balance After', 'output', 'number'),
				],
			),
			new PipelineActionDescriptor(
				key: self::ACTION_ADJUST_POINTS,
				label: 'Adjust Loyalty Points',
				pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Credits or debits loyalty points on a customer account.',
				inputSockets: [
					new PipelineSocketDefinition('user_id', 'User ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('delta_points', 'Delta Points', 'input', 'number', required: true),
					new PipelineSocketDefinition('qualifying', 'Counts Toward VIP Tier', 'input', 'boolean', required: false),
				],
				outputSockets: [
					new PipelineSocketDefinition('ledger_id', 'Ledger ID', 'output', 'number'),
					new PipelineSocketDefinition('balance_after', 'Balance After', 'output', 'number'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_AWARD_POINTS => $this->awardHandler,
			self::ACTION_ADJUST_POINTS => $this->adjustHandler,
			default => null,
		};
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['ecommerce_loyalty_program', 'ecommerce_loyalty_tier'], true);
	}

	/**
	 * @return array{label: string, path: string}
	 */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return match ($contextType) {
			'ecommerce_loyalty_tier' => ['label' => 'Open VIP Tiers', 'path' => '/ecommerce/loyalty?tab=tiers'],
			default => ['label' => 'Open Loyalty Program', 'path' => '/ecommerce/loyalty?tab=program'],
		};
	}
}
