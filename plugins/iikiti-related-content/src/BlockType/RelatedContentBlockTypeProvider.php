<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\BlockType;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;
use iikiti\Extension\RelatedContent\RelatedContentBundle;

final readonly class RelatedContentBlockTypeProvider implements BlockTypeInterface
{
	#[\Override]
	public function getBlockTypes(): array
	{
		return [
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'related_content',
				label: 'Related Content',
				category: 'dynamic',
				contentFields: [
					[
						'key' => 'title',
						'label' => 'Heading',
						'type' => 'text',
						'default' => 'Related content',
					],
					[
						'key' => 'kind',
						'label' => 'Recommendation Type',
						'type' => 'select',
						'default' => 'related',
						'options' => [
							['label' => 'Related (Similar)', 'value' => 'related'],
							['label' => 'Goes With (Complementary)', 'value' => 'goes_with'],
							['label' => 'Both', 'value' => 'both'],
						],
					],
					[
						'key' => 'limit',
						'label' => 'Max Items',
						'type' => 'number',
						'default' => 6,
						'min' => 1,
						'max' => 24,
					],
					[
						'key' => 'types',
						'label' => 'Allowed Types',
						'type' => 'string_list',
						'default' => [],
					],
					[
						'key' => 'layout',
						'label' => 'Layout',
						'type' => 'select',
						'default' => 'grid',
						'options' => [
							['label' => 'Grid', 'value' => 'grid'],
							['label' => 'List', 'value' => 'list'],
							['label' => 'Carousel', 'value' => 'carousel'],
						],
					],
					[
						'key' => 'showImages',
						'label' => 'Show Images',
						'type' => 'toggle',
						'default' => true,
					],
					[
						'key' => 'sourceObjectId',
						'label' => 'Override Source Object ID',
						'type' => 'number',
						'default' => 0,
						'min' => 0,
					],
				],
				styleFields: [],
				renderTemplate: '@RelatedContent/blocks/related_content.twig',
				source: RelatedContentBundle::PLUGIN_SLUG,
				wrapperTag: 'section',
			)),
		];
	}
}
