<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;

final class DamEnrichmentAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return DamEnrichmentConfig::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'AI DAM Enrichment',
				'/dam-enrichment',
				'sparkles',
				30,
				[],
				'ROLE_SUPER_ADMIN',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/dam-enrichment',
				title: 'AI DAM Enrichment',
				type: 'custom',
				component: 'DamEnrichmentSettings',
				permission: 'ROLE_SUPER_ADMIN',
				description: 'Configure AI provider, WCAG alt text locales, hybrid OCR, and publish gating.',
				bundle: '/admin-plugins/iikiti-dam-enrichment/dist/admin.js',
			),
			new AdminScreen(
				path: '/dam-enrichment/review',
				title: 'Review AI DAM Enrichment',
				type: 'custom',
				component: 'DamEnrichmentReview',
				permission: 'ROLE_ADMIN',
				description: 'Review, edit, approve, or reject AI-generated DAM metadata and OCR.',
				bundle: '/admin-plugins/iikiti-dam-enrichment/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
