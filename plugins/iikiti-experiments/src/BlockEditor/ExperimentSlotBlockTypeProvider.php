<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\BlockEditor;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;
use iikiti\Extension\Experiments\ExperimentsBundle;

/**
 * Registers the `experiment_slot` container block for block-level A/B testing & personalization.
 */
final class ExperimentSlotBlockTypeProvider implements BlockTypeInterface
{
	public function getBlockTypes(): array
	{
		return [
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'experiment_slot',
				label: 'Experiment Slot',
				category: 'Optimization',
				acceptsChildren: true,
				contentFields: [
					['key' => 'experimentSlug', 'label' => 'Experiment Slug', 'type' => 'text', 'default' => ''],
					['key' => 'antiFlickerMs', 'label' => 'Anti-Flicker Timeout (ms)', 'type' => 'number', 'default' => 250],
				],
				renderTemplate: '@Experiments/blocks/experiment_slot.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: ExperimentsBundle::PLUGIN_SLUG,
			)),
		];
	}
}
