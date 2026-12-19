<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;

final class SubscriptionsPipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public const string GROUP = 'E-Commerce Subscriptions';

	public const string TRIGGER_PAYMENT_FAILED = 'ecommerce.subscription.payment_failed';
	public const string TRIGGER_DUNNING_EXHAUSTED = 'ecommerce.subscription.dunning_exhausted';
	public const string TRIGGER_RECOVERED = 'ecommerce.subscription.recovered';
	public const string TRIGGER_PAYMENT_METHOD_UPDATED = 'ecommerce.subscription.payment_method_updated';

	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_PAYMENT_FAILED,
				label: 'Subscription Payment Failed',
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a subscription renewal or dunning retry charge fails (no raw tokens or credentials emitted).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('plan_id', 'Plan ID', 'output', 'number'),
					new PipelineSocketDefinition('attempt_number', 'Attempt Number', 'output', 'number'),
					new PipelineSocketDefinition('decline_type', 'Decline Type', 'output', 'string'),
					new PipelineSocketDefinition('decline_code', 'Decline Code', 'output', 'string'),
					new PipelineSocketDefinition('grace_period_ends_at', 'Grace Period Ends At', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_DUNNING_EXHAUSTED,
				label: 'Subscription Dunning Exhausted',
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when dunning retries exhaust or grace expires and the subscription is expired or suspended.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('plan_id', 'Plan ID', 'output', 'number'),
					new PipelineSocketDefinition('state', 'Terminal State', 'output', 'string'),
					new PipelineSocketDefinition('attempts', 'Attempt Count', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_RECOVERED,
				label: 'Subscription Recovered',
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a past_due or suspended subscription is recovered after payment settlement.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('plan_id', 'Plan ID', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_PAYMENT_METHOD_UPDATED,
				label: 'Subscription Payment Method Updated',
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires after a customer completes a verified hosted payment-method update session.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}
}
