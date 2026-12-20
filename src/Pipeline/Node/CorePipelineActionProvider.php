<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

final readonly class CorePipelineActionProvider implements PipelineActionProviderInterface
{
	private const ALL_MODES = [
		PipelineExecutionMode::ASYNC,
		PipelineExecutionMode::INTERACTIVE,
		PipelineExecutionMode::FRONTEND,
	];

	private const SERVER_MODES = [
		PipelineExecutionMode::ASYNC,
		PipelineExecutionMode::INTERACTIVE,
	];

	public function __construct(
		private StringUtilNodeHandler $stringHandler,
		private NumberUtilNodeHandler $numberHandler,
		private ArrayUtilNodeHandler $arrayHandler,
		private ConditionNodeHandler $conditionHandler,
		private FlowControlNodeHandler $flowControlHandler,
		private TransformNodeHandler $transformHandler,
		private CoreActionNodeHandler $coreActionHandler,
	) {
	}

	/**
	 * @return list<PipelineActionDescriptor>
	 */
	public function getActions(): array
	{
		return [
			// Conditions & Gates
			new PipelineActionDescriptor(
				key: 'core.condition.if',
				label: 'If Condition',
				kind: PipelineNodeKind::CONDITION,
				group: 'Conditions & Gates',
				description: 'Routes execution to true or false branch based on a structured predicate.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('in', 'Input', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('true', 'True', 'output', 'core.flow', maxConnections: null),
					new PipelineSocketDefinition('false', 'False', 'output', 'core.flow', maxConnections: null),
					new PipelineSocketDefinition('matched', 'Matched', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.condition.switch',
				label: 'Switch Router',
				kind: PipelineNodeKind::CONDITION,
				group: 'Conditions & Gates',
				description: 'Routes execution to matching case branch or default.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('value', 'Value', 'input', 'core.any'),
				],
				outputSockets: [
					new PipelineSocketDefinition('default', 'Default', 'output', 'core.flow', maxConnections: null),
					new PipelineSocketDefinition('value', 'Value', 'output', 'core.any', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.condition.gate',
				label: 'Condition Gate (Continue / Stop / Error)',
				kind: PipelineNodeKind::CONDITION,
				group: 'Conditions & Gates',
				description: 'Continues if condition passes; otherwise stops silently or throws a structured error.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('in', 'Input', 'input', 'core.any'),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Continue', 'output', 'core.any', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.condition.consent_check',
				label: 'Consent Check',
				kind: PipelineNodeKind::CONDITION,
				group: 'Conditions & Gates',
				description: 'Checks whether the visitor has granted consent for a privacy category.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.flow', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('granted', 'Granted', 'output', 'core.flow', maxConnections: null),
					new PipelineSocketDefinition('denied', 'Denied', 'output', 'core.flow', maxConnections: null),
					new PipelineSocketDefinition('granted_flag', 'Granted Flag', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.flow.stop',
				label: 'Stop Pipeline',
				kind: PipelineNodeKind::FLOW_CONTROL,
				group: 'Flow Control',
				description: 'Halts execution either silently or by throwing a structured error.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [],
			),
			new PipelineActionDescriptor(
				key: 'core.flow.split',
				label: 'Splitter (Fan-Out)',
				kind: PipelineNodeKind::FLOW_CONTROL,
				group: 'Flow Control',
				description: 'Splits a list into per-item downstream executions with a bounded maxItems cap.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('list', 'List', 'input', 'core.list', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('items', 'Items', 'output', 'core.list', maxConnections: null),
					new PipelineSocketDefinition('item', 'Item', 'output', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('total', 'Total', 'output', 'core.number', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.flow.combine',
				label: 'Combiner (Aggregator)',
				kind: PipelineNodeKind::FLOW_CONTROL,
				group: 'Flow Control',
				description: 'Collects split items or multi-branch inputs into a list, merged object, string, sum, or count.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('items', 'Items', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('list', 'List', 'output', 'core.list', maxConnections: null),
					new PipelineSocketDefinition('record', 'Record', 'output', 'core.record', maxConnections: null),
					new PipelineSocketDefinition('result', 'Result', 'output', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('count', 'Count', 'output', 'core.number', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.merge.join',
				label: 'Merge Branches',
				kind: PipelineNodeKind::FLOW_CONTROL,
				group: 'Flow Control',
				description: 'Joins multiple upstream branches into a single downstream flow.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('in', 'Inputs', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Merged', 'output', 'core.record', maxConnections: null),
				],
			),

			// Data Utilities
			new PipelineActionDescriptor(
				key: 'core.util.string',
				label: 'String Utility',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'String manipulation: concat, template, split, join, replace, regex extract, trim, case, slugify, truncate, encode/decode.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('value', 'Value', 'input', 'core.string'),
					new PipelineSocketDefinition('append', 'Append', 'input', 'core.string'),
					new PipelineSocketDefinition('list', 'List', 'input', 'core.list'),
				],
				outputSockets: [
					new PipelineSocketDefinition('result', 'Result', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('list', 'Parts', 'output', 'core.list', maxConnections: null),
					new PipelineSocketDefinition('matched', 'Matched', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.util.number',
				label: 'Number / Math Utility',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'Arithmetic, rounding, clamping, min/max, and number/currency formatting.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('a', 'A', 'input', 'core.number'),
					new PipelineSocketDefinition('b', 'B', 'input', 'core.number'),
				],
				outputSockets: [
					new PipelineSocketDefinition('result', 'Result', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('formatted', 'Formatted', 'output', 'core.string', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.util.array',
				label: 'Array / List Utility',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'Array manipulation: filter, map/pluck, find, slice, sort, unique, flatten, concat, length, includes, first/last.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('list', 'List', 'input', 'core.list'),
					new PipelineSocketDefinition('other', 'Other List', 'input', 'core.list'),
					new PipelineSocketDefinition('needle', 'Needle', 'input', 'core.any'),
				],
				outputSockets: [
					new PipelineSocketDefinition('list', 'List', 'output', 'core.list', maxConnections: null),
					new PipelineSocketDefinition('item', 'Item', 'output', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('count', 'Count', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('matched', 'Matched', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.transform.map_fields',
				label: 'Map Fields',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'Maps fields from an input record into a new structured record.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('record', 'Record', 'input', 'core.record'),
				],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Mapped Record', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.transform.redact',
				label: 'Redact Sensitive Fields',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'Masks sensitive keys (passwords, tokens, PII) in a record.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('record', 'Record', 'input', 'core.record'),
				],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Redacted Record', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.transform.json_parse',
				label: 'JSON Parse',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'Parses a JSON string into a structured JSON value.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('value', 'JSON String', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('json', 'JSON', 'output', 'core.json', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.transform.json_stringify',
				label: 'JSON Stringify',
				kind: PipelineNodeKind::TRANSFORM,
				group: 'Utilities',
				description: 'Serializes a value into a JSON string.',
				executionModes: self::ALL_MODES,
				inputSockets: [
					new PipelineSocketDefinition('value', 'Value', 'input', 'core.any'),
				],
				outputSockets: [
					new PipelineSocketDefinition('result', 'JSON String', 'output', 'core.string', maxConnections: null),
				],
			),

			// Core Server Actions
			new PipelineActionDescriptor(
				key: 'core.action.send_email',
				label: 'Send Email',
				kind: PipelineNodeKind::ACTION,
				group: 'Communications',
				description: 'Sends an email through the core EmailSenderInterface.',
				executionModes: self::SERVER_MODES,
				inputSockets: [
					new PipelineSocketDefinition('recipient', 'Recipient', 'input', 'core.email', accepts: ['core.string', 'core.list', 'core.user']),
					new PipelineSocketDefinition('subject', 'Subject', 'input', 'core.string'),
					new PipelineSocketDefinition('text', 'Text Body', 'input', 'core.string'),
					new PipelineSocketDefinition('html', 'HTML Body', 'input', 'core.string'),
					new PipelineSocketDefinition('context', 'Template Context', 'input', 'core.record'),
				],
				outputSockets: [
					new PipelineSocketDefinition('sent', 'Sent', 'output', 'core.boolean', maxConnections: null),
					new PipelineSocketDefinition('messageId', 'Message ID', 'output', 'core.string', maxConnections: null),
				],
				isOutboundChannel: true,
				outboundChannelType: 'email',
			),
			new PipelineActionDescriptor(
				key: 'core.action.send_in_app_notification',
				label: 'Send In-App Notification',
				kind: PipelineNodeKind::ACTION,
				group: 'Communications',
				description: 'Routes an in-app notification through NotificationDispatcher respecting user preferences.',
				executionModes: self::SERVER_MODES,
				inputSockets: [
					new PipelineSocketDefinition('title', 'Title', 'input', 'core.string'),
					new PipelineSocketDefinition('body', 'Body', 'input', 'core.string'),
					new PipelineSocketDefinition('actionUrl', 'Action URL', 'input', 'core.url', accepts: ['core.string']),
					new PipelineSocketDefinition('recipientUserIds', 'Recipient User IDs', 'input', 'core.list'),
					new PipelineSocketDefinition('recipientRoleKeys', 'Recipient Role Keys', 'input', 'core.list'),
				],
				outputSockets: [
					new PipelineSocketDefinition('createdCount', 'Created Count', 'output', 'core.number', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.action.audit_log',
				label: 'Record Audit Log',
				kind: PipelineNodeKind::ACTION,
				group: 'System',
				description: 'Writes an entry via core AuditRecorder.',
				executionModes: self::SERVER_MODES,
				inputSockets: [
					new PipelineSocketDefinition('summary', 'Summary', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('logged', 'Logged', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.action.http_request',
				label: 'HTTP Request',
				kind: PipelineNodeKind::ACTION,
				group: 'Integrations',
				description: 'Performs an SSRF-guarded outbound HTTP request.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('url', 'URL', 'input', 'core.url', accepts: ['core.string']),
					new PipelineSocketDefinition('body', 'JSON Body', 'input', 'core.record', accepts: ['core.json']),
				],
				outputSockets: [
					new PipelineSocketDefinition('statusCode', 'Status Code', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('body', 'Response Body', 'output', 'core.string', maxConnections: null),
				],
				isOutboundChannel: true,
				outboundChannelType: 'webhook',
				secretReferenceFields: ['credentialRef'],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			'core.util.string' => $this->stringHandler,
			'core.util.number' => $this->numberHandler,
			'core.util.array' => $this->arrayHandler,
			'core.condition.if', 'core.condition.switch', 'core.condition.gate', 'core.flow.stop' => $this->conditionHandler,
			'core.flow.split', 'core.flow.combine', 'core.merge.join' => $this->flowControlHandler,
			'core.transform.map_fields', 'core.transform.redact', 'core.transform.json_parse', 'core.transform.json_stringify' => $this->transformHandler,
			'core.condition.consent_check', 'core.action.send_email', 'core.action.send_in_app_notification', 'core.action.audit_log', 'core.action.http_request' => $this->coreActionHandler,
			default => null,
		};
	}
}
