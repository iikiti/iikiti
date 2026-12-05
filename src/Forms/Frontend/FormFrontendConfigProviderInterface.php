<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Frontend;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point for add-on plugins (e.g., iikiti-forms-analytics, iikiti-forms-partial)
 * to contribute public, non-secret runtime configuration into `/api/forms/public/{slug}/bootstrap`.
 */
#[AutoconfigureTag('iikiti.forms.frontend_config_provider')]
interface FormFrontendConfigProviderInterface
{
	public function getExtensionKey(): string;

	/**
	 * @return array<string,mixed>|null
	 */
	public function getFrontendConfig(int $siteId, int $formId, string $formSlug): ?array;
}
