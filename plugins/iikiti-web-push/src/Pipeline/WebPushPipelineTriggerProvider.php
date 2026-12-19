<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;

final class WebPushPipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public const string TRIGGER_SUBSCRIBED = 'web_push.subscribed';
	public const string TRIGGER_UNSUBSCRIBED = 'web_push.unsubscribed';

	public function getTriggers(): array
	{
		$outputs = [
			new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
			new PipelineSocketDefinition('subscription_id', 'Subscription ID', 'output', 'number'),
			new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
			new PipelineSocketDefinition('topic_slugs', 'Topic Slugs', 'output', 'array'),
			new PipelineSocketDefinition('locale', 'Locale', 'output', 'string'),
			new PipelineSocketDefinition('consent_categories', 'Consent Categories', 'output', 'array'),
		];

		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_SUBSCRIBED,
				label: 'Web Push Subscribed',
				pluginSlug: WebPushConsentDeclarationProvider::PLUGIN_SLUG,
				group: 'Web Push',
				description: 'Fires when a browser creates or updates a Web Push subscription (omits capability URLs and secrets).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: $outputs,
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_UNSUBSCRIBED,
				label: 'Web Push Unsubscribed',
				pluginSlug: WebPushConsentDeclarationProvider::PLUGIN_SLUG,
				group: 'Web Push',
				description: 'Fires when a browser unsubscribes from Web Push notifications (omits capability URLs and secrets).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: $outputs,
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}
}
