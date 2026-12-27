<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal\BlockType;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;
use iikiti\Extension\CustomerPortal\CustomerPortalBundle;

/**
 * Registers the Unified Customer / Member Portal Block Suite and optional
 * server-side gated content paywall block.
 */
final readonly class CustomerPortalBlockTypeProvider implements BlockTypeInterface
{
	public const BLOCK_HUB = 'portal_hub';
	public const BLOCK_ORDERS = 'portal_orders';
	public const BLOCK_RETURNS = 'portal_returns';
	public const BLOCK_SUBSCRIPTIONS = 'portal_subscriptions';
	public const BLOCK_LICENSES = 'portal_licenses';
	public const BLOCK_LOYALTY = 'portal_loyalty';
	public const BLOCK_ADDRESSES = 'portal_addresses';
	public const BLOCK_PROFILE = 'portal_profile';
	public const BLOCK_SECURITY = 'portal_security';
	public const BLOCK_PAYWALL = 'portal_paywall';
	public const BLOCK_B2B_COMPANY = 'portal_b2b_company';
	public const BLOCK_B2B_APPROVALS = 'portal_b2b_approvals';
	public const BLOCK_B2B_RFQS = 'portal_b2b_rfqs';
	public const BLOCK_B2B_INVOICES = 'portal_b2b_invoices';
	public const BLOCK_B2B_QUICK_ORDER = 'portal_b2b_quick_order';

	/** @var list<string> */
	public const ALL_TYPES = [
		self::BLOCK_HUB,
		self::BLOCK_ORDERS,
		self::BLOCK_RETURNS,
		self::BLOCK_SUBSCRIPTIONS,
		self::BLOCK_LICENSES,
		self::BLOCK_LOYALTY,
		self::BLOCK_ADDRESSES,
		self::BLOCK_PROFILE,
		self::BLOCK_SECURITY,
		self::BLOCK_PAYWALL,
		self::BLOCK_B2B_COMPANY,
		self::BLOCK_B2B_APPROVALS,
		self::BLOCK_B2B_RFQS,
		self::BLOCK_B2B_INVOICES,
		self::BLOCK_B2B_QUICK_ORDER,
	];

	#[\Override]
	public function getBlockTypes(): array
	{
		$source = CustomerPortalBundle::PLUGIN_SLUG;
		$elementFields = CommonBlockFields::elementFields();

		return array_map(
			static fn (BlockType $bt): BlockType => CommonBlockFields::withCommonStyleFields($bt),
			[
				new BlockType(
					type: self::BLOCK_HUB,
					label: 'Customer Portal Hub',
					category: 'portal',
					acceptsChildren: true,
					allowedChildTypes: [],
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'My Account'],
						['key' => 'layout', 'label' => 'Layout', 'type' => 'select', 'default' => 'tabs', 'options' => ['tabs', 'sidebar', 'stacked']],
						['key' => 'signInHeading', 'label' => 'Sign-In Prompt Heading', 'type' => 'text', 'default' => 'Sign in to your account'],
						['key' => 'signInBody', 'label' => 'Sign-In Prompt Body', 'type' => 'textarea', 'default' => 'Access your orders, subscriptions, downloads, saved addresses, and security settings.'],
						['key' => 'loginUrl', 'label' => 'Login URL', 'type' => 'url', 'default' => '/login'],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_hub.twig',
					defaults: ['heading' => 'My Account', 'layout' => 'tabs', 'loginUrl' => '/login'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_ORDERS,
					label: 'Portal: Order History & Downloads',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Orders & Downloads'],
						['key' => 'pageSize', 'label' => 'Orders per page', 'type' => 'number', 'default' => 10],
						['key' => 'showInvoices', 'label' => 'Show invoice downloads', 'type' => 'checkbox', 'default' => true],
						['key' => 'showDownloads', 'label' => 'Show digital downloads', 'type' => 'checkbox', 'default' => true],
						['key' => 'allowSelfCancel', 'label' => 'Allow order self-cancellation', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_orders.twig',
					defaults: ['heading' => 'Orders & Downloads', 'pageSize' => 10, 'showInvoices' => true, 'showDownloads' => true, 'allowSelfCancel' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_RETURNS,
					label: 'Portal: Self-Service Returns',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Returns (RMA)'],
						['key' => 'policyNotice', 'label' => 'Return Policy Notice', 'type' => 'textarea', 'default' => 'Eligible paid or shipped orders can be submitted for return review.'],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_returns.twig',
					defaults: ['heading' => 'Returns (RMA)'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_SUBSCRIPTIONS,
					label: 'Portal: Subscriptions',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Subscriptions'],
						['key' => 'allowPause', 'label' => 'Allow pause / resume', 'type' => 'checkbox', 'default' => true],
						['key' => 'allowPlanChange', 'label' => 'Allow upgrade / downgrade', 'type' => 'checkbox', 'default' => true],
						['key' => 'allowCancel', 'label' => 'Allow cancellation', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_subscriptions.twig',
					defaults: ['heading' => 'Subscriptions', 'allowPause' => true, 'allowPlanChange' => true, 'allowCancel' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_LICENSES,
					label: 'Portal: Software Licenses',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Software Licenses'],
						['key' => 'allowReveal', 'label' => 'Allow key reveal & copy', 'type' => 'checkbox', 'default' => true],
						['key' => 'allowDeactivate', 'label' => 'Allow device deactivation', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_licenses.twig',
					defaults: ['heading' => 'Software Licenses', 'allowReveal' => true, 'allowDeactivate' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_LOYALTY,
					label: 'Portal: Loyalty Points & VIP Tier',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Loyalty & Rewards'],
						['key' => 'ledgerLimit', 'label' => 'Recent ledger entries', 'type' => 'number', 'default' => 20],
						['key' => 'showTierBenefits', 'label' => 'Show VIP tier benefits', 'type' => 'checkbox', 'default' => true],
						['key' => 'allowBirthdayOptIn', 'label' => 'Allow birthday bonus opt-in', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_loyalty.twig',
					defaults: ['heading' => 'Loyalty & Rewards', 'ledgerLimit' => 20, 'showTierBenefits' => true, 'allowBirthdayOptIn' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_ADDRESSES,
					label: 'Portal: Saved Addresses',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Saved Addresses'],
						['key' => 'enableAutocomplete', 'label' => 'Enable address autocomplete', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_addresses.twig',
					defaults: ['heading' => 'Saved Addresses', 'enableAutocomplete' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_PROFILE,
					label: 'Portal: Profile & Preferences',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Profile & Preferences'],
						['key' => 'allowLocaleEdit', 'label' => 'Allow locale selection', 'type' => 'checkbox', 'default' => true],
						['key' => 'allowTimeZoneEdit', 'label' => 'Allow timezone selection', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_profile.twig',
					defaults: ['heading' => 'Profile & Preferences', 'allowLocaleEdit' => true, 'allowTimeZoneEdit' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_SECURITY,
					label: 'Portal: Passkeys & MFA Security',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [
						['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Security & Sign-In'],
						['key' => 'showPasskeys', 'label' => 'Show passkeys (WebAuthn)', 'type' => 'checkbox', 'default' => true],
						['key' => 'showTotp', 'label' => 'Show authenticator app (TOTP)', 'type' => 'checkbox', 'default' => true],
						['key' => 'showEmailMfa', 'label' => 'Show email verification codes', 'type' => 'checkbox', 'default' => true],
						['key' => 'showBackupCodes', 'label' => 'Show backup recovery codes', 'type' => 'checkbox', 'default' => true],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_security.twig',
					defaults: ['heading' => 'Security & Sign-In', 'showPasskeys' => true, 'showTotp' => true, 'showEmailMfa' => true, 'showBackupCodes' => true],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_PAYWALL,
					label: 'Member Paywall / Gated Content',
					category: 'portal',
					acceptsChildren: true,
					allowedChildTypes: [],
					contentFields: [
						['key' => 'gateMode', 'label' => 'Gate Mode', 'type' => 'select', 'default' => 'subscription', 'options' => ['subscription', 'user_group', 'role', 'authenticated']],
						['key' => 'requiredPlanIds', 'label' => 'Required Subscription Plan IDs (comma-separated, blank = any)', 'type' => 'text', 'default' => ''],
						['key' => 'requiredGroupIds', 'label' => 'Required User Group IDs (comma-separated)', 'type' => 'text', 'default' => ''],
						['key' => 'requiredRoles', 'label' => 'Required Roles (comma-separated)', 'type' => 'text', 'default' => 'ROLE_MEMBER'],
						['key' => 'teaserTitle', 'label' => 'Teaser Heading', 'type' => 'text', 'default' => 'Members-Only Content'],
						['key' => 'teaserBody', 'label' => 'Teaser Message', 'type' => 'textarea', 'default' => 'Subscribe or sign in to unlock this content.'],
						['key' => 'ctaLabel', 'label' => 'Subscribe CTA Label', 'type' => 'text', 'default' => 'View Plans'],
						['key' => 'ctaUrl', 'label' => 'Subscribe CTA URL', 'type' => 'url', 'default' => '/pricing'],
						['key' => 'loginLabel', 'label' => 'Sign-In CTA Label', 'type' => 'text', 'default' => 'Sign In'],
						['key' => 'loginUrl', 'label' => 'Sign-In URL', 'type' => 'url', 'default' => '/login'],
					],
					renderTemplate: '@CustomerPortal/blocks/portal_paywall.twig',
					defaults: [
						'gateMode' => 'subscription',
						'teaserTitle' => 'Members-Only Content',
						'teaserBody' => 'Subscribe or sign in to unlock this content.',
						'ctaLabel' => 'View Plans',
						'ctaUrl' => '/pricing',
						'loginLabel' => 'Sign In',
						'loginUrl' => '/login',
					],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_B2B_COMPANY,
					label: 'Portal: B2B Company & Team',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Company Account']],
					renderTemplate: '@CustomerPortal/blocks/portal_b2b_company.twig',
					defaults: ['heading' => 'Company Account'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_B2B_APPROVALS,
					label: 'Portal: B2B Purchase Approvals',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Purchase Approvals']],
					renderTemplate: '@CustomerPortal/blocks/portal_b2b_approvals.twig',
					defaults: ['heading' => 'Purchase Approvals'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_B2B_RFQS,
					label: 'Portal: B2B Quotes (RFQs)',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Requests for Quote']],
					renderTemplate: '@CustomerPortal/blocks/portal_b2b_rfqs.twig',
					defaults: ['heading' => 'Requests for Quote'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_B2B_INVOICES,
					label: 'Portal: B2B Net-Terms Invoices',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Invoices & Statements']],
					renderTemplate: '@CustomerPortal/blocks/portal_b2b_invoices.twig',
					defaults: ['heading' => 'Invoices & Statements'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
				new BlockType(
					type: self::BLOCK_B2B_QUICK_ORDER,
					label: 'Portal: B2B Quick-Order Pad',
					category: 'portal',
					acceptsChildren: false,
					contentFields: [['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Quick Order']],
					renderTemplate: '@CustomerPortal/blocks/portal_b2b_quick_order.twig',
					defaults: ['heading' => 'Quick Order'],
					elementFields: $elementFields,
					source: $source,
					wrapperTag: 'section',
				),
			],
		);
	}
}
