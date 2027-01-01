<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Pipeline;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;

final readonly class WebPushPipelineActionProvider implements PipelineActionProviderInterface
{
	public const string ACTION_SEND_NOTIFICATION = 'web_push.send_notification';

	public function __construct(
		private SendWebPushNotificationActionHandler $sendHandler,
	) {
	}

	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_SEND_NOTIFICATION,
				label: 'Send Web Push Notification',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: WebPushConsentDeclarationProvider::PLUGIN_SLUG,
				group: 'Web Push',
				description: 'Queues a consent-gated Web Push notification campaign targeting topics, tags, or a specific user ID.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('title', 'Title', 'input', 'core.string', required: true),
					new PipelineSocketDefinition('body', 'Body', 'input', 'core.string', required: true),
					new PipelineSocketDefinition('click_url', 'Click URL', 'input', 'core.string'),
					new PipelineSocketDefinition('topic_slugs', 'Topic Slugs', 'input', 'core.list'),
					new PipelineSocketDefinition('user_id', 'User ID', 'input', 'core.number'),
					new PipelineSocketDefinition('tags', 'Tags', 'input', 'core.list'),
					new PipelineSocketDefinition('icon_url', 'Icon URL', 'input', 'core.string'),
					new PipelineSocketDefinition('image_url', 'Image URL', 'input', 'core.string'),
					new PipelineSocketDefinition('urgency', 'Urgency', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('campaign_id', 'Campaign ID', 'output', 'core.number'),
					new PipelineSocketDefinition('status', 'Status', 'output', 'core.string'),
					new PipelineSocketDefinition('dispatched', 'Dispatched', 'output', 'core.boolean'),
				],
				configSchema: [
					'title' => ['type' => 'string', 'label' => 'Default Title'],
					'body' => ['type' => 'string', 'label' => 'Default Body'],
					'click_url' => ['type' => 'string', 'label' => 'Default Click URL', 'default' => '/'],
					'topic_slugs' => ['type' => 'array', 'label' => 'Target Topic Slugs'],
					'consent_category' => [
						'type' => 'select',
						'label' => 'Consent Category',
						'options' => [ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL],
						'default' => ConsentCategory::MARKETING,
					],
					'urgency' => [
						'type' => 'select',
						'label' => 'Urgency',
						'options' => ['very-low', 'low', 'normal', 'high'],
						'default' => 'normal',
					],
				],
				isOutboundChannel: true,
				outboundChannelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				requiredConsentCategories: [ConsentCategory::MARKETING],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return self::ACTION_SEND_NOTIFICATION === $actionKey ? $this->sendHandler : null;
	}
}
