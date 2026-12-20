<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Provider;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

/**
 * Registers the async Visual Pipeline trigger emitted when a delete or
 * unpublish breaks one or more inbound cross-entity references.
 */
final class ReferencePipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'core.references.broken_detected',
				label: 'Broken Reference Detected',
				pluginSlug: 'core',
				group: 'Content',
				description: 'Fires post-commit when deleting, unpublishing, or moving an entity breaks one or more live inbound references.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'out', 'number'),
					new PipelineSocketDefinition('target_type', 'Target Type', 'out', 'string'),
					new PipelineSocketDefinition('target_id', 'Target ID', 'out', 'string'),
					new PipelineSocketDefinition('broken_reason', 'Broken Reason', 'out', 'string'),
					new PipelineSocketDefinition('impacted_count', 'Impacted Count', 'out', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}
}
