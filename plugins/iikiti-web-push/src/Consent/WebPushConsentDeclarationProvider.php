<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;

final readonly class WebPushConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public const string PLUGIN_SLUG = 'iikiti-web-push';
	public const string SERVICE_MARKETING = 'web_push_marketing';
	public const string SERVICE_FUNCTIONAL = 'web_push_functional';
	public const string PROMPT_STATE_STORAGE_KEY = 'iikiti_web_push_prompt_state';

	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: self::PLUGIN_SLUG,
			services: [
				new ServiceDeclaration(
					serviceKey: self::SERVICE_MARKETING,
					name: 'Web Push Marketing & Promotional Notifications',
					category: ConsentCategory::MARKETING,
				),
				new ServiceDeclaration(
					serviceKey: self::SERVICE_FUNCTIONAL,
					name: 'Web Push Editorial & Service Alerts',
					category: ConsentCategory::FUNCTIONAL,
				),
			],
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: self::PROMPT_STATE_STORAGE_KEY,
					category: ConsentCategory::FUNCTIONAL,
					purpose: 'Remembers whether the visitor dismissed or accepted the Web Push soft-prompt banner.',
				),
			],
		);
	}
}
