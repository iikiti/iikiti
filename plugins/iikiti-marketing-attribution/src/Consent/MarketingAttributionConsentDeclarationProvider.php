<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;

final readonly class MarketingAttributionConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string
	{
		return 'iikiti-marketing-attribution';
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: 'iikiti-marketing-attribution',
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: 'iikiti:attribution*',
					category: ConsentCategory::MARKETING,
					purpose: 'First-touch and last-touch marketing attribution parameters',
					serviceKey: 'iikiti-marketing-attribution',
				),
			],
		);
	}
}
