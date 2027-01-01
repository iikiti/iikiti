<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineDefinitionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineDefinitionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\Communications\Mail\HubEmailSender;

/**
 * Registers email delivery lifecycle triggers (`comm.email_sent`, `comm.email_failed`),
 * the resend action (`comm.resend_email`), starter Global Pipelines (disabled by default),
 * and contextual Admin UI links for iikiti-communications.
 */
final readonly class CommunicationsPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineDefinitionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public function __construct(
		private ResendEmailActionHandler $resendHandler,
	) {
	}

	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'comm.email_sent',
				label: 'Email Sent',
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Fired after an outbound email or resend attempt succeeds.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('message_id', 'Message ID', 'out', 'number'),
					new PipelineSocketDefinition('site_id', 'Site ID', 'out', 'number'),
					new PipelineSocketDefinition('sender_key', 'Sender Key', 'out', 'string'),
					new PipelineSocketDefinition('category', 'Category', 'out', 'string'),
					new PipelineSocketDefinition('recipient', 'Recipient', 'out', 'string'),
					new PipelineSocketDefinition('transport_id', 'Transport ID', 'out', 'number'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'out', 'string'),
					new PipelineSocketDefinition('attempt_count', 'Attempt Count', 'out', 'number'),
					new PipelineSocketDefinition('is_retry', 'Is Retry', 'out', 'boolean'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: 'comm.email_failed',
				label: 'Email Failed',
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Fired when an outbound email or resend attempt fails. Suppressed for alert senders to prevent alert storms.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('message_id', 'Message ID', 'out', 'number'),
					new PipelineSocketDefinition('site_id', 'Site ID', 'out', 'number'),
					new PipelineSocketDefinition('sender_key', 'Sender Key', 'out', 'string'),
					new PipelineSocketDefinition('category', 'Category', 'out', 'string'),
					new PipelineSocketDefinition('recipient', 'Recipient', 'out', 'string'),
					new PipelineSocketDefinition('transport_id', 'Transport ID', 'out', 'number'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'out', 'string'),
					new PipelineSocketDefinition('error_reason', 'Error Reason', 'out', 'string'),
					new PipelineSocketDefinition('error_code', 'Error Code', 'out', 'string'),
					new PipelineSocketDefinition('attempt_count', 'Attempt Count', 'out', 'number'),
					new PipelineSocketDefinition('is_retry', 'Is Retry', 'out', 'boolean'),
					new PipelineSocketDefinition('can_resend', 'Can Resend', 'out', 'boolean'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'comm.resend_email',
				label: 'Resend Email Message',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Resends a stored email copy using the default route, next-priority backup provider, or a specific transport.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('message_id', 'Message ID', 'in', 'number', required: true),
					new PipelineSocketDefinition('strategy', 'Routing Strategy', 'in', 'string'),
					new PipelineSocketDefinition('transport_id', 'Transport ID Override', 'in', 'number'),
				],
				outputSockets: [
					new PipelineSocketDefinition('status', 'Status', 'out', 'string'),
					new PipelineSocketDefinition('attempt_count', 'Attempt Count', 'out', 'number'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'out', 'string'),
					new PipelineSocketDefinition('error_reason', 'Error Reason', 'out', 'string'),
				],
				configSchema: [
					'strategy' => ['type' => 'select', 'default' => 'next_priority_transport', 'options' => ['next_priority_transport', 'default', 'specific_transport']],
					'transport_id' => ['type' => 'integer', 'default' => null],
					'max_attempts' => ['type' => 'integer', 'default' => 3],
				],
				isOutboundChannel: true,
				outboundChannelType: 'email_notification',
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return 'comm.resend_email' === $actionKey ? $this->resendHandler : null;
	}

	public function getDefinitions(): array
	{
		$failoverGraph = new PipelineGraph(
			nodes: [
				new PipelineNode('trigger_1', PipelineNodeKind::TRIGGER, 'comm.email_failed', 'Email Failed', 80.0, 120.0),
				new PipelineNode('cond_1', PipelineNodeKind::CONDITION, 'core.condition.if', 'Can Resend (< 3 attempts)', 340.0, 120.0, config: [
					'expression' => 'can_resend == true && attempt_count < 3',
				]),
				new PipelineNode('resend_1', PipelineNodeKind::ACTION, 'comm.resend_email', 'Resend via Backup Provider', 620.0, 120.0, config: [
					'strategy' => 'next_priority_transport',
					'max_attempts' => 3,
				]),
			],
			edges: [
				new PipelineEdge('e1', 'trigger_1', 'message_id', 'resend_1', 'message_id'),
				new PipelineEdge('e2', 'trigger_1', 'can_resend', 'cond_1', 'value'),
				new PipelineEdge('e3', 'cond_1', 'true', 'resend_1', 'trigger'),
			],
		);

		$alertGraph = new PipelineGraph(
			nodes: [
				new PipelineNode('trigger_1', PipelineNodeKind::TRIGGER, 'comm.email_failed', 'Email Failed', 80.0, 120.0),
				new PipelineNode('cond_1', PipelineNodeKind::CONDITION, 'core.condition.if', 'Repeated Failure (>= 2)', 340.0, 120.0, config: [
					'expression' => 'attempt_count >= 2',
				]),
			],
			edges: [
				new PipelineEdge('e1', 'trigger_1', 'attempt_count', 'cond_1', 'value'),
			],
		);

		return [
			new PipelineDefinitionDescriptor(
				definitionKey: 'comm.global_failover_resend',
				slug: 'comm-global-failover-resend',
				name: 'Global Email Failover Resend',
				category: 'Communications',
				executionMode: PipelineExecutionMode::ASYNC,
				graph: $failoverGraph,
				ownerType: 'plugin',
				ownerPlugin: HubEmailSender::PLUGIN_SLUG,
				description: 'Automatically resends failed emails through the next-priority backup transport provider (disabled by default).',
				lockPolicy: new PipelineLockPolicy(deletable: false),
				enabledByDefault: false,
			),
			new PipelineDefinitionDescriptor(
				definitionKey: 'comm.global_failure_alert',
				slug: 'comm-global-failure-alert',
				name: 'Global Email Failure Alert',
				category: 'Communications',
				executionMode: PipelineExecutionMode::ASYNC,
				graph: $alertGraph,
				ownerType: 'plugin',
				ownerPlugin: HubEmailSender::PLUGIN_SLUG,
				description: 'Starter global pipeline to wire custom alerts/notifications (Slack, Teams, webhook, email) when emails fail repeatedly (disabled by default).',
				lockPolicy: new PipelineLockPolicy(deletable: false),
				enabledByDefault: false,
			),
		];
	}

	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['comm_transports', 'comm_deliveries', 'iikiti-communications'], true);
	}

	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		return match ($contextType) {
			'comm_transports' => ['label' => 'Email Failover & Alert Pipelines', 'path' => '#/pipelines?group=Communications&scope=global'],
			'comm_deliveries' => ['label' => 'Email Failure Pipelines', 'path' => '#/pipelines?group=Communications'],
			default => ['label' => 'Communications Pipelines', 'path' => '#/pipelines?group=Communications'],
		};
	}
}
