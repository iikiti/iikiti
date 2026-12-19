<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;

final readonly class SubscriptionsPipelineActionProvider implements PipelineActionProviderInterface
{
	public const string ACTION_RETRY_DUNNING = 'ecommerce.subscription.retry_dunning';
	public const string ACTION_EXTEND_GRACE = 'ecommerce.subscription.extend_grace';

	public function __construct(
		private RetryDunningActionHandler $retryHandler,
		private ExtendGraceActionHandler $extendGraceHandler,
	) {
	}

	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_RETRY_DUNNING,
				label: 'Retry Subscription Dunning Payment',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				group: SubscriptionsPipelineTriggerProvider::GROUP,
				description: 'Triggers an idempotent off-session payment retry for a past_due subscription.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
					new PipelineSocketDefinition('action', 'Outcome Action', 'output', 'string'),
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
				],
			),
			new PipelineActionDescriptor(
				key: self::ACTION_EXTEND_GRACE,
				label: 'Extend Subscription Grace Period',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				group: SubscriptionsPipelineTriggerProvider::GROUP,
				description: 'Extends the grace period for a past_due subscription by the specified number of hours (max 90 days).',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('hours', 'Extension Hours', 'input', 'number'),
					new PipelineSocketDefinition('reason', 'Reason', 'input', 'string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
					new PipelineSocketDefinition('grace_period_ends_at', 'New Grace End', 'output', 'string'),
					new PipelineSocketDefinition('extended', 'Extended', 'output', 'boolean'),
				],
				configSchema: [
					'hours' => ['type' => 'number', 'label' => 'Default Extension Hours', 'default' => 72],
					'reason' => ['type' => 'string', 'label' => 'Reason', 'default' => 'Extended by pipeline'],
				],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_RETRY_DUNNING => $this->retryHandler,
			self::ACTION_EXTEND_GRACE => $this->extendGraceHandler,
			default => null,
		};
	}
}
