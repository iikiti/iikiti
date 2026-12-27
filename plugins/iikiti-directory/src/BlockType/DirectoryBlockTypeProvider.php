<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\BlockType;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;
use iikiti\Extension\Directory\DirectoryBundle;

final readonly class DirectoryBlockTypeProvider implements BlockTypeInterface
{
	public function getBlockTypes(): array
	{
		return [
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'directory_facets',
				label: 'Directory Facets',
				category: 'directory',
				contentFields: [
					['key' => 'directorySlug', 'label' => 'Directory Slug', 'type' => 'text', 'required' => true],
					['key' => 'showSearch', 'label' => 'Show Keyword Search', 'type' => 'checkbox', 'default' => true],
					['key' => 'showSort', 'label' => 'Show Sort Selector', 'type' => 'checkbox', 'default' => true],
				],
				styleFields: [],
				renderTemplate: '@Directory/blocks/directory_facets.twig',
				source: DirectoryBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'directory_table',
				label: 'Directory Table',
				category: 'directory',
				contentFields: [
					['key' => 'directorySlug', 'label' => 'Directory Slug', 'type' => 'text', 'required' => true],
					['key' => 'pageSize', 'label' => 'Items Per Page', 'type' => 'number', 'default' => 20],
				],
				styleFields: [],
				renderTemplate: '@Directory/blocks/directory_table.twig',
				source: DirectoryBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'directory_grid',
				label: 'Directory Card Grid',
				category: 'directory',
				contentFields: [
					['key' => 'directorySlug', 'label' => 'Directory Slug', 'type' => 'text', 'required' => true],
					['key' => 'pageSize', 'label' => 'Items Per Page', 'type' => 'number', 'default' => 12],
					['key' => 'columns', 'label' => 'Columns', 'type' => 'number', 'default' => 3],
				],
				styleFields: [],
				renderTemplate: '@Directory/blocks/directory_grid.twig',
				source: DirectoryBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'directory_map',
				label: 'Directory Map',
				category: 'directory',
				contentFields: [
					['key' => 'directorySlug', 'label' => 'Directory Slug', 'type' => 'text', 'required' => true],
					['key' => 'height', 'label' => 'Map Height (px)', 'type' => 'number', 'default' => 420],
					['key' => 'syncBounds', 'label' => 'Sync Bounding Box Filter', 'type' => 'checkbox', 'default' => true],
				],
				styleFields: [],
				renderTemplate: '@Directory/blocks/directory_map.twig',
				source: DirectoryBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'directory_submission_form',
				label: 'Directory Submission Form',
				category: 'directory',
				contentFields: [
					['key' => 'profileSlug', 'label' => 'Submission Profile Slug', 'type' => 'text', 'required' => true],
					['key' => 'submitLabel', 'label' => 'Submit Button Label', 'type' => 'text', 'default' => 'Submit Listing for Review'],
				],
				styleFields: [],
				renderTemplate: '@Directory/blocks/directory_submission_form.twig',
				source: DirectoryBundle::PLUGIN_SLUG,
			)),
		];
	}
}
