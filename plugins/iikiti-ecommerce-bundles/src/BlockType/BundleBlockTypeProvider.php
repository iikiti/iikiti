<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\BlockType;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;

final readonly class BundleBlockTypeProvider implements BlockTypeInterface
{
	public const BLOCK_BUNDLE_BUILDER = 'ecommerce_bundle_builder';
	public const BLOCK_CART_CROSS_SELLS = 'ecommerce_cart_cross_sells';
	public const BLOCK_CHECKOUT_UPSELLS = 'ecommerce_checkout_upsells';
	public const BLOCK_POST_PURCHASE_UPSELL = 'ecommerce_post_purchase_upsell';

	/** @var list<string> */
	public const ALL_TYPES = [
		self::BLOCK_BUNDLE_BUILDER,
		self::BLOCK_CART_CROSS_SELLS,
		self::BLOCK_CHECKOUT_UPSELLS,
		self::BLOCK_POST_PURCHASE_UPSELL,
	];

	#[\Override]
	public function getBlockTypes(): array
	{
		$source = EcommerceBundlesBundle::PLUGIN_SLUG;
		$elementFields = CommonBlockFields::elementFields();

		return array_map(
			static fn (BlockType $bt): BlockType => CommonBlockFields::withCommonStyleFields($bt),
			[
				new BlockType(
					type: self::BLOCK_BUNDLE_BUILDER,
					label: 'Product Bundle Builder',
					category: 'ecommerce',
					acceptsChildren: false,
					contentFields: [
						['key' => 'bundleId', 'label' => 'Bundle ID', 'type' => 'number', 'default' => 0],
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Build Your Bundle'],
						['key' => 'ctaLabel', 'label' => 'Button Label', 'type' => 'text', 'default' => 'Add Bundle to Cart'],
						['key' => 'showSavings', 'label' => 'Show Bundle Savings', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@EcommerceBundles/blocks/bundle_builder.twig',
					defaults: ['bundleId' => 0, 'heading' => 'Build Your Bundle', 'ctaLabel' => 'Add Bundle to Cart', 'showSavings' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_CART_CROSS_SELLS,
					label: 'Cart Cross-Sells & Upsells',
					category: 'ecommerce',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Complete Your Order'],
						['key' => 'maxItems', 'label' => 'Max Recommendations', 'type' => 'number', 'default' => 4],
					],
					renderTemplate: '@EcommerceBundles/blocks/cart_cross_sells.twig',
					defaults: ['heading' => 'Complete Your Order', 'maxItems' => 4],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_CHECKOUT_UPSELLS,
					label: 'Checkout Add-On Offers',
					category: 'ecommerce',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Recommended Add-Ons'],
						['key' => 'maxItems', 'label' => 'Max Recommendations', 'type' => 'number', 'default' => 3],
					],
					renderTemplate: '@EcommerceBundles/blocks/checkout_upsells.twig',
					defaults: ['heading' => 'Recommended Add-Ons', 'maxItems' => 3],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_POST_PURCHASE_UPSELL,
					label: 'Post-Purchase Upsell Offer',
					category: 'ecommerce',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Special One-Time Offer'],
						['key' => 'ctaLabel', 'label' => 'Button Label', 'type' => 'text', 'default' => 'Accept Offer'],
					],
					renderTemplate: '@EcommerceBundles/blocks/post_purchase_upsell.twig',
					defaults: ['heading' => 'Special One-Time Offer', 'ctaLabel' => 'Accept Offer'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
			],
		);
	}
}
