<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;

final readonly class ContentOptimizationConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string
	{
		return 'iikiti-content-optimization';
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: 'iikiti-content-optimization',
			services: [
				new ServiceDeclaration(
					serviceKey: 'ga4',
					name: 'Google Analytics 4',
					category: ConsentCategory::ANALYTICS,
					domains: ['www.googletagmanager.com', 'www.google-analytics.com'],
					privacyPolicyUrl: 'https://policies.google.com/privacy',
				),
				new ServiceDeclaration(
					serviceKey: 'plausible',
					name: 'Plausible Analytics',
					category: ConsentCategory::ANALYTICS,
					domains: ['plausible.io'],
					privacyPolicyUrl: 'https://plausible.io/privacy',
				),
				new ServiceDeclaration(
					serviceKey: 'fathom',
					name: 'Fathom Analytics',
					category: ConsentCategory::ANALYTICS,
					domains: ['cdn.usefathom.com'],
					privacyPolicyUrl: 'https://usefathom.com/privacy',
				),
			],
		);
	}
}
