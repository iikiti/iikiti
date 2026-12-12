<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Web;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;
use iikiti\Extension\ContentOptimization\Service\ContentOptimizationSettings;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataProviderRegistry;

final class ContentOptimizationFrontendConfigContributor implements FrontendConfigContributorInterface
{
	public function __construct(
		private readonly ?PluginActivationChecker $activationChecker = null,
		private readonly ?ContentOptimizationSettings $optimizationSettings = null,
		private readonly ?ApplicationRegistry $applications = null,
		private readonly ?StructuredDataProviderRegistry $structuredDataProviders = null,
	) {
	}

	public function contributeConfig(int $contextId, string $contextType, User $user, array $settingsContext): array
	{
		$defaults = is_array($settingsContext['seoPreviewDefaults'] ?? null) ? $settingsContext['seoPreviewDefaults'] : [];
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return [
				'contentOptimizationEnabled' => false,
				'seoPreviewDefaults' => $defaults,
				'structuredDataSchemas' => [],
			];
		}

		$site = SiteRegistry::getCurrent();
		$enabled = null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite('iikiti-content-optimization', $site) :
			in_array('iikiti-content-optimization', $site->getEnabledPlugins(), true);

		$structuredDataSchemas = [];
		if ($enabled && null !== $this->structuredDataProviders && null !== $this->optimizationSettings) {
			$appDefaults = null !== $this->applications && $this->applications->hasCurrentApplication() ?
				$this->optimizationSettings->applicationDefaults($this->applications->getCurrent()) :
				$this->optimizationSettings->defaults();
			$overrides = $this->optimizationSettings->siteOverrides($site);
			$effective = $this->optimizationSettings->resolve($appDefaults, $overrides)['effective'];
			$sdSettings = is_array($effective['structuredData'] ?? null) ? $effective['structuredData'] : [];
			$structuredDataSchemas = array_values($this->structuredDataProviders->catalogForSite($site, $sdSettings));
		}

		return [
			'contentOptimizationEnabled' => $enabled,
			'seoPreviewDefaults' => $defaults,
			'structuredDataSchemas' => $structuredDataSchemas,
		];
	}
}
