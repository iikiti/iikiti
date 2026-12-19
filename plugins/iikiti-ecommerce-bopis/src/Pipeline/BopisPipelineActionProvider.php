<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;

final readonly class BopisPipelineActionProvider implements PipelineActionProviderInterface
{
	public const string ACTION_MARK_READY = 'bopis.mark_ready';
	public const string ACTION_SEND_REMINDER = 'bopis.send_pickup_reminder';

	public function __construct(
		private MarkPickupReadyActionHandler $markReadyHandler,
		private SendPickupReminderActionHandler $sendReminderHandler,
	) {
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_MARK_READY,
				label: 'Mark BOPIS Pickup Ready',
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				group: BopisPipelineTriggerProvider::GROUP,
				description: 'Marks a BOPIS pickup order ready and notifies the customer.',
				inputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('pickup_order_id', 'Pickup Order ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
					new PipelineSocketDefinition('expires_at', 'Expires At', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineActionDescriptor(
				key: self::ACTION_SEND_REMINDER,
				label: 'Send BOPIS Pickup Reminder',
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				group: BopisPipelineTriggerProvider::GROUP,
				description: 'Sends a pickup-ready reminder email for a waiting BOPIS order.',
				inputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('pickup_order_id', 'Pickup Order ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('sent', 'Sent', 'output', 'boolean'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_MARK_READY => $this->markReadyHandler,
			self::ACTION_SEND_REMINDER => $this->sendReminderHandler,
			default => null,
		};
	}
}
