<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\BlockEditor;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;

/**
 * Registers the `breadcrumbs` Block Editor widget.
 */
final class BreadcrumbsBlockTypeProvider implements BlockTypeInterface
{
	public function getBlockTypes(): array
	{
		return [
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'breadcrumbs',
				label: 'Breadcrumbs',
				category: 'Navigation & SEO',
				acceptsChildren: false,
				contentFields: [
					['key' => 'separator', 'label' => 'Separator', 'type' => 'text', 'default' => '/'],
					['key' => 'showHome', 'label' => 'Show Home Link', 'type' => 'toggle', 'default' => true],
					['key' => 'homeLabel', 'label' => 'Home Label (optional)', 'type' => 'text', 'default' => ''],
					['key' => 'showCurrent', 'label' => 'Show Current Page', 'type' => 'toggle', 'default' => true],
					['key' => 'emitMicrodata', 'label' => 'Emit BreadcrumbList Microdata (disable when JSON-LD is active)', 'type' => 'toggle', 'default' => false],
				],
				renderTemplate: '@ContentOptimization/blocks/breadcrumbs.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: 'iikiti-content-optimization',
			)),
		];
	}
}
