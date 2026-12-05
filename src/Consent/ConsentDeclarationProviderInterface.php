<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by plugins that set cookies, browser storage keys, third-party
 * scripts, or embedded content so the CMP and Leak Auditor can enforce consent.
 */
#[AutoconfigureTag('iikiti.consent.declaration_provider')]
interface ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string;

	public function getConsentDeclarations(): ConsentPluginDeclaration;
}
