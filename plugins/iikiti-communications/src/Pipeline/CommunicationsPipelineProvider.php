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
 * Registers email delivery lifecycle triggers (`comm.email_sent`, `comm.email_failed`,
 * `comm.email_route`), actions (`comm.resend_email`, `comm.select_transport`),
 * starter Global Pipelines (disabled by default), and contextual Admin UI links.
 */
final readonly class CommunicationsPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineDefinitionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public function __construct(
		private ResendEmailActionHandler $resendHandler,
		private ?SelectTransportActionHandler $selectTransportHandler = null,
	) {
	}

	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'comm.email_route',
				label: 'Email Outbound Route',
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Evaluated before outbound delivery (bounded timeout, fail-open to priority order) to select the default and ordered backup email relays.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'core.number'),
					new PipelineSocketDefinition('sender_key', 'Sender Key', 'output', 'core.string'),
					new PipelineSocketDefinition('category', 'Category', 'output', 'core.string'),
					new PipelineSocketDefinition('recipient', 'Recipient', 'output', 'core.string'),
					new PipelineSocketDefinition('subject', 'Subject', 'output', 'core.string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: 'comm.email_sent',
				label: 'Email Sent',
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Fired after an outbound email or resend attempt succeeds.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('message_id', 'Message ID', 'output', 'core.number'),
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'core.number'),
					new PipelineSocketDefinition('sender_key', 'Sender Key', 'output', 'core.string'),
					new PipelineSocketDefinition('category', 'Category', 'output', 'core.string'),
					new PipelineSocketDefinition('recipient', 'Recipient', 'output', 'core.string'),
					new PipelineSocketDefinition('transport_id', 'Transport ID', 'output', 'core.number'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'output', 'core.string'),
					new PipelineSocketDefinition('attempt_count', 'Attempt Count', 'output', 'core.number'),
					new PipelineSocketDefinition('is_retry', 'Is Retry', 'output', 'core.boolean'),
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
					new PipelineSocketDefinition('message_id', 'Message ID', 'output', 'core.number'),
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'core.number'),
					new PipelineSocketDefinition('sender_key', 'Sender Key', 'output', 'core.string'),
					new PipelineSocketDefinition('category', 'Category', 'output', 'core.string'),
					new PipelineSocketDefinition('recipient', 'Recipient', 'output', 'core.string'),
					new PipelineSocketDefinition('transport_id', 'Transport ID', 'output', 'core.number'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'output', 'core.string'),
					new PipelineSocketDefinition('error_reason', 'Error Reason', 'output', 'core.string'),
					new PipelineSocketDefinition('error_code', 'Error Code', 'output', 'core.string'),
					new PipelineSocketDefinition('attempt_count', 'Attempt Count', 'output', 'core.number'),
					new PipelineSocketDefinition('is_retry', 'Is Retry', 'output', 'core.boolean'),
					new PipelineSocketDefinition('can_resend', 'Can Resend', 'output', 'core.boolean'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'comm.select_transport',
				label: 'Select Email Relay Chain',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Sets the primary default email relay and ordered backup relays for outbound delivery.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('primary_transport_id', 'Primary Transport ID', 'input', 'core.number', required: true),
					new PipelineSocketDefinition('backup_transport_ids', 'Backup Transport IDs', 'input', 'core.list'),
					new PipelineSocketDefinition('fallback_to_priority', 'Fallback to Priority Order', 'input', 'core.boolean'),
				],
				outputSockets: [
					new PipelineSocketDefinition('primary_transport_id', 'Primary Transport ID', 'output', 'core.number'),
					new PipelineSocketDefinition('backup_transport_ids', 'Backup Transport IDs', 'output', 'core.list'),
					new PipelineSocketDefinition('fallback_to_priority', 'Fallback to Priority Order', 'output', 'core.boolean'),
				],
				configSchema: [
					'primary_transport_id' => ['type' => 'integer', 'default' => null],
					'backup_transport_ids' => ['type' => 'array', 'default' => []],
					'fallback_to_priority' => ['type' => 'boolean', 'default' => true],
				],
			),
			new PipelineActionDescriptor(
				key: 'comm.resend_email',
				label: 'Resend Email Message',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				group: 'Communications',
				description: 'Resends a stored email copy using the default route, next-priority backup provider, or a specific transport.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('trigger', 'Trigger', 'input', 'core.any'),
					new PipelineSocketDefinition('message_id', 'Message ID', 'input', 'core.number', required: true),
					new PipelineSocketDefinition('strategy', 'Routing Strategy', 'input', 'core.string'),
					new PipelineSocketDefinition('transport_id', 'Transport ID Override', 'input', 'core.number'),
				],
				outputSockets: [
					new PipelineSocketDefinition('status', 'Status', 'output', 'core.string'),
					new PipelineSocketDefinition('attempt_count', 'Attempt Count', 'output', 'core.number'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'output', 'core.string'),
					new PipelineSocketDefinition('error_reason', 'Error Reason', 'output', 'core.string'),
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
		return match ($actionKey) {
			'comm.resend_email' => $this->resendHandler,
			'comm.select_transport' => $this->selectTransportHandler ?? new SelectTransportActionHandler(),
			default => null,
		};
	}

	public function getDefinitions(): array
	{
		$failoverGraph = new PipelineGraph(
			nodes: [
				new PipelineNode(id: 'trigger_1', key: 'comm.email_failed', kind: PipelineNodeKind::TRIGGER, label: 'Email Failed', position: ['x' => 80.0, 'y' => 120.0]),
				new PipelineNode(id: 'cond_1', key: 'core.condition.if', kind: PipelineNodeKind::CONDITION, label: 'Can Resend (< 3 attempts)', config: [
					'rule' => [
						'field' => 'in',
						'op' => 'eq',
						'value' => true,
					],
				], position: ['x' => 340.0, 'y' => 120.0]),
				new PipelineNode(id: 'resend_1', key: 'comm.resend_email', kind: PipelineNodeKind::ACTION, label: 'Resend via Backup Provider', config: [
					'strategy' => 'next_priority_transport',
					'max_attempts' => 3,
				], position: ['x' => 620.0, 'y' => 120.0]),
			],
			edges: [
				new PipelineEdge('e1', 'trigger_1', 'message_id', 'resend_1', 'message_id'),
				new PipelineEdge('e2', 'trigger_1', 'can_resend', 'cond_1', 'in'),
				new PipelineEdge('e3', 'cond_1', 'true', 'resend_1', 'trigger'),
			],
		);

		$alertGraph = new PipelineGraph(
			nodes: [
				new PipelineNode(id: 'trigger_1', key: 'comm.email_failed', kind: PipelineNodeKind::TRIGGER, label: 'Email Failed', position: ['x' => 80.0, 'y' => 120.0]),
				new PipelineNode(id: 'cond_1', key: 'core.condition.if', kind: PipelineNodeKind::CONDITION, label: 'Repeated Failure (>= 2)', config: [
					'rule' => [
						'field' => 'in',
						'op' => 'gte',
						'value' => 2,
					],
				], position: ['x' => 340.0, 'y' => 120.0]),
			],
			edges: [
				new PipelineEdge('e1', 'trigger_1', 'attempt_count', 'cond_1', 'in'),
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
				description: 'Starter global pipeline to wire custom alerts/notifications (user notification, web push, webhook, email) when emails fail repeatedly (disabled by default).',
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
