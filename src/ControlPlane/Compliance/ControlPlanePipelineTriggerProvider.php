<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Compliance;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

/**
 * Registers Visual Pipelines lifecycle triggers for Remote Site Runtimes.
 * Never emits raw keys, tokens, or credentials in trigger output sockets.
 */
final class ControlPlanePipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'runtime.enrolled',
				label: 'Site Runtime Enrolled',
				pluginSlug: 'core',
				group: 'Control Plane',
				description: 'Fired after a Remote Site Runtime completes cryptographic enrollment.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('runtime_uuid', 'Runtime UUID', 'out', 'string'),
					new PipelineSocketDefinition('site_uuid', 'Site UUID', 'out', 'string'),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'runtime.health_degraded',
				label: 'Site Runtime Health Degraded',
				pluginSlug: 'core',
				group: 'Control Plane',
				description: 'Fired when a Remote Site Runtime reports degraded health or misses heartbeats.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('runtime_uuid', 'Runtime UUID', 'out', 'string'),
					new PipelineSocketDefinition('site_uuid', 'Site UUID', 'out', 'string'),
					new PipelineSocketDefinition('status', 'Status', 'out', 'string'),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'runtime.plugins_reconciled',
				label: 'Site Runtime Plugins Reconciled',
				pluginSlug: 'core',
				group: 'Control Plane',
				description: 'Fired when a Remote Site Runtime ACKs a plugin reconciliation command.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('runtime_uuid', 'Runtime UUID', 'out', 'string'),
					new PipelineSocketDefinition('site_uuid', 'Site UUID', 'out', 'string'),
					new PipelineSocketDefinition('plugins_hash', 'Plugins Hash', 'out', 'string'),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'runtime.sync_failed',
				label: 'Site Runtime Sync Failed',
				pluginSlug: 'core',
				group: 'Control Plane',
				description: 'Fired when a Control Plane command exhausts retry attempts.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('runtime_uuid', 'Runtime UUID', 'out', 'string'),
					new PipelineSocketDefinition('command_type', 'Command Type', 'out', 'string'),
				],
			),
		];
	}
}
