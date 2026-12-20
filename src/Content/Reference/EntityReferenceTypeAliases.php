<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

/**
 * Single canonical type-alias normalizer shared across contributors,
 * federated usage providers, lifecycle subscribers, and API controllers.
 */
final class EntityReferenceTypeAliases
{
	/** @var array<string, string> */
	private const ALIAS_MAP = [
		'reusableblock' => 'reusable_block',
		'reusable-block' => 'reusable_block',
		'reusable_block' => 'reusable_block',
		'customcontententry' => 'custom_content_entry',
		'custom-content-entry' => 'custom_content_entry',
		'custom_content_entry' => 'custom_content_entry',
		'navigationmenu' => 'navigation_menu',
		'navigation-menu' => 'navigation_menu',
		'navigation_menu' => 'navigation_menu',
		'contenttypedefinition' => 'content_type',
		'content_type_definition' => 'content_type',
		'content-type' => 'content_type',
		'content_type' => 'content_type',
		'taxonomyterm' => 'taxonomy_term',
		'taxonomy-term' => 'taxonomy_term',
		'taxonomy_term' => 'taxonomy_term',
		'uploadeddigitalasset' => 'digital_asset',
		'externaldigitalasset' => 'digital_asset',
		'digitalasset' => 'digital_asset',
		'digital-asset' => 'digital_asset',
		'digital_asset' => 'digital_asset',
		'asset' => 'digital_asset',
		'formdefinition' => 'form',
		'form_definition' => 'form',
		'redirectrule' => 'redirect',
		'redirect_rule' => 'redirect',
		'productbundle' => 'product_bundle',
		'product_bundle' => 'product_bundle',
		'merchandisingrule' => 'merchandising_rule',
		'merchandising_rule' => 'merchandising_rule',
		'pricelistentry' => 'price_list_entry',
		'price_list_entry' => 'price_list_entry',
	];

	public static function normalize(string $type): string
	{
		$normalized = strtolower(trim($type));
		if ('' === $normalized) {
			return '';
		}

		if (str_starts_with($normalized, 'ct_')) {
			return 'content_type';
		}

		return self::ALIAS_MAP[$normalized] ?? $normalized;
	}
}
