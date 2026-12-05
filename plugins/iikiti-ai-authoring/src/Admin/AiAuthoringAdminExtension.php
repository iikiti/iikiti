<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

final class AiAuthoringAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return AiAuthoringConfig::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'AI Authoring',
				'/ai-authoring',
				'sparkles',
				35,
				[],
				'ROLE_SUPER_ADMIN',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ai-authoring',
				title: 'AI Page & Block Authoring',
				type: 'custom',
				component: 'AiAuthoringSettings',
				permission: 'ROLE_SUPER_ADMIN',
				description: 'Configure AI layout provider (OpenAI, Gemini, Anthropic, Ollama), encrypted API keys, and generation guardrails.',
				bundle: '/admin-plugins/iikiti-ai-authoring/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
