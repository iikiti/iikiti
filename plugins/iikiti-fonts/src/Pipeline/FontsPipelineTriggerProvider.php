<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\Fonts\Controller\FontAssetController;

/**
 * Registers lifecycle triggers for self-hosted font families without emitting
 * any raw storage keys or secrets in trigger payloads.
 */
final readonly class FontsPipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public const string TRIGGER_UPLOADED = 'fonts.family.uploaded';
	public const string TRIGGER_DELETED = 'fonts.family.deleted';

	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	#[\Override]
	public function getTriggers(): array
	{
		$sockets = [
			new PipelineSocketDefinition('family_id', 'Font Family ID', 'out', 'number'),
			new PipelineSocketDefinition('slug', 'Family Slug', 'out', 'string'),
			new PipelineSocketDefinition('family_name', 'Family Name', 'out', 'string'),
			new PipelineSocketDefinition('scope_type', 'Scope Type', 'out', 'string'),
			new PipelineSocketDefinition('scope_id', 'Scope ID', 'out', 'number'),
			new PipelineSocketDefinition('variant_count', 'Variant Count', 'out', 'number'),
		];

		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_UPLOADED,
				label: 'Font Family Uploaded',
				pluginSlug: FontAssetController::PLUGIN_SLUG,
				group: 'Web Fonts',
				description: 'Fired after a self-hosted font family or variant is uploaded and processed.',
				outputSockets: $sockets,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_DELETED,
				label: 'Font Family Deleted',
				pluginSlug: FontAssetController::PLUGIN_SLUG,
				group: 'Web Fonts',
				description: 'Fired after a self-hosted font family is deleted.',
				outputSockets: $sockets,
			),
		];
	}
}
