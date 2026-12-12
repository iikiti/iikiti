<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\BlockEditor;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;

/**
 * Registers custom Business & Local Location block widgets for the block editor.
 */
final class BusinessLocationBlockTypeProvider implements BlockTypeInterface
{
	public function getBlockTypes(): array
	{
		return [
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'business_field',
				label: 'Business / Location Field',
				category: 'Business & Locations',
				acceptsChildren: false,
				contentFields: [
					['key' => 'targetKind', 'label' => 'Source', 'type' => 'select', 'default' => 'business', 'options' => [
						['value' => 'business', 'label' => 'Business'],
						['value' => 'location', 'label' => 'Location'],
					]],
					['key' => 'slug', 'label' => 'Slug (or "primary")', 'type' => 'text', 'default' => 'primary'],
					['key' => 'field', 'label' => 'Field', 'type' => 'select', 'default' => 'phone', 'options' => [
						['value' => 'name', 'label' => 'Name'],
						['value' => 'legal_name', 'label' => 'Legal Name'],
						['value' => 'abbreviation', 'label' => 'Abbreviation'],
						['value' => 'phone', 'label' => 'Phone'],
						['value' => 'email', 'label' => 'Email'],
						['value' => 'address', 'label' => 'Address'],
						['value' => 'website', 'label' => 'Website'],
					]],
					['key' => 'format', 'label' => 'Format', 'type' => 'select', 'default' => 'plain', 'options' => [
						['value' => 'plain', 'label' => 'Plain text'],
						['value' => 'tel', 'label' => 'Clickable Phone (tel:)'],
						['value' => 'mailto', 'label' => 'Clickable Email (mailto:)'],
						['value' => 'address_multiline', 'label' => 'Multi-line Address'],
						['value' => 'microdata', 'label' => 'Schema Microdata'],
					]],
				],
				renderTemplate: '@BusinessLocations/blocks/business_field.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: 'iikiti-business-locations',
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'location_card',
				label: 'Location Card',
				category: 'Business & Locations',
				acceptsChildren: false,
				contentFields: [
					['key' => 'slug', 'label' => 'Location Slug (or "primary")', 'type' => 'text', 'default' => 'primary'],
					['key' => 'showHours', 'label' => 'Show Opening Hours', 'type' => 'toggle', 'default' => true],
					['key' => 'emitMicrodata', 'label' => 'Emit LocalBusiness Microdata', 'type' => 'toggle', 'default' => false],
				],
				renderTemplate: '@BusinessLocations/blocks/location_card.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: 'iikiti-business-locations',
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'locations_directory',
				label: 'Locations Directory',
				category: 'Business & Locations',
				acceptsChildren: false,
				contentFields: [
					['key' => 'businessSlug', 'label' => 'Filter by Business Slug (optional)', 'type' => 'text', 'default' => ''],
					['key' => 'columns', 'label' => 'Columns', 'type' => 'number', 'default' => 2, 'min' => 1, 'max' => 4],
				],
				renderTemplate: '@BusinessLocations/blocks/locations_directory.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: 'iikiti-business-locations',
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'opening_hours',
				label: 'Opening Hours',
				category: 'Business & Locations',
				acceptsChildren: false,
				contentFields: [
					['key' => 'slug', 'label' => 'Location Slug (or "primary")', 'type' => 'text', 'default' => 'primary'],
					['key' => 'emitMicrodata', 'label' => 'Emit OpeningHours Microdata', 'type' => 'toggle', 'default' => true],
				],
				renderTemplate: '@BusinessLocations/blocks/opening_hours.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: 'iikiti-business-locations',
			)),
		];
	}
}
