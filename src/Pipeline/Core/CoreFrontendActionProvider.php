<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Core;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

final class CoreFrontendActionProvider implements PipelineActionProviderInterface
{
	/**
	 * @return list<PipelineActionDescriptor>
	 */
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'frontend.ui.show_toast',
				label: 'Show Toast Notification',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End UI',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
					new PipelineSocketDefinition('message', 'Message', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('shown', 'Shown', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'frontend.ui.open_modal',
				label: 'Open Modal',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End UI',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('opened', 'Opened', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'frontend.ui.toggle_class',
				label: 'Toggle CSS Class',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End UI',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Done', 'output', 'core.flow', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'frontend.ui.set_text',
				label: 'Set Element Text',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End UI',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('text', 'Text', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Done', 'output', 'core.flow', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'frontend.ui.set_field_value',
				label: 'Set Form Field Value',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End UI',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('value', 'Value', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Done', 'output', 'core.flow', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'frontend.ui.redirect',
				label: 'Browser Redirect (Safe URL)',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End UI',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('url', 'URL', 'input', 'core.url', accepts: ['core.string']),
				],
				outputSockets: [],
			),
			new PipelineActionDescriptor(
				key: 'frontend.storage.set_local',
				label: 'Set localStorage (Consent-Gated)',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End Storage',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('value', 'Value', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('stored', 'Stored', 'output', 'core.boolean', maxConnections: null),
				],
				requiredConsentCategories: ['preferences'],
			),
			new PipelineActionDescriptor(
				key: 'frontend.storage.set_session',
				label: 'Set sessionStorage (Consent-Gated)',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End Storage',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('value', 'Value', 'input', 'core.string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('stored', 'Stored', 'output', 'core.boolean', maxConnections: null),
				],
				requiredConsentCategories: ['preferences'],
			),
			new PipelineActionDescriptor(
				key: 'frontend.analytics.track',
				label: 'Track Analytics Event (Consent-Gated)',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End Analytics',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('payload', 'Event Payload', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('tracked', 'Tracked', 'output', 'core.boolean', maxConnections: null),
				],
				requiredConsentCategories: ['analytics'],
			),
			new PipelineActionDescriptor(
				key: 'frontend.api.invoke_pipeline',
				label: 'Invoke Server Pipeline (CSRF Bridge)',
				kind: PipelineNodeKind::ACTION,
				group: 'Front-End Bridge',
				executionModes: [PipelineExecutionMode::FRONTEND],
				inputSockets: [
					new PipelineSocketDefinition('payload', 'Payload', 'input', 'core.any', maxConnections: null),
				],
				outputSockets: [
					new PipelineSocketDefinition('statusCode', 'HTTP Status', 'output', 'core.number', maxConnections: null),
				],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		// Front-end actions execute in assets/js/pipeline-runtime.ts, never on the server.
		return null;
	}
}
