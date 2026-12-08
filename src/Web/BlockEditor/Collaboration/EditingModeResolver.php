<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;

/**
 * Resolves the effective block editor editing mode across the 3-tier hierarchy:
 * Target (`editing_mode` property) -> Site (`configuration.editor_editing_mode`)
 * -> Application (`configuration.editor_editing_mode`) -> Default (`collaborative`).
 */
final readonly class EditingModeResolver
{
	public const string CONFIG_KEY = 'editor_editing_mode';
	public const string TARGET_PROPERTY_KEY = 'editing_mode';

	public function __construct(
		private ?SiteRepository $sites = null,
		private ?ApplicationRepository $applications = null,
	) {
	}

	public function resolveForApplication(Application $application): EditingMode
	{
		return EditingMode::tryFromNullable($application->getConfiguration()->get(self::CONFIG_KEY)) ??
			EditingMode::Collaborative;
	}

	public function resolveForSite(Site $site, ?Application $application = null): ResolvedEditingMode
	{
		$app = $application ?? $this->sites?->getApplicationBySite($site) ?? $this->defaultApplication();
		$appRaw = $app?->getConfiguration()->get(self::CONFIG_KEY);
		$appParsed = EditingMode::tryFromNullable($appRaw);
		$appSetting = $appParsed ?? EditingMode::Collaborative;

		$siteSetting = EditingModeOverride::tryFromNullable($site->getConfiguration()->get(self::CONFIG_KEY)) ??
			EditingModeOverride::Inherit;

		$siteEffective = $siteSetting->toEditingMode();
		if (null !== $siteEffective) {
			return new ResolvedEditingMode(
				effectiveMode: $siteEffective,
				source: 'site',
				targetSetting: EditingModeOverride::Inherit,
				siteSetting: $siteSetting,
				applicationSetting: $appSetting,
			);
		}

		return new ResolvedEditingMode(
			effectiveMode: $appSetting,
			source: null !== $appParsed ? 'application' : 'default',
			targetSetting: EditingModeOverride::Inherit,
			siteSetting: EditingModeOverride::Inherit,
			applicationSetting: $appSetting,
		);
	}

	public function resolveForTarget(DbObject $target, ?Site $site = null, ?Application $application = null): ResolvedEditingMode
	{
		$targetSetting = EditingModeOverride::tryFromNullable(
			$target->getProperties()->get(self::TARGET_PROPERTY_KEY)?->getValue(),
		) ?? EditingModeOverride::Inherit;

		$resolvedSite = $site ?? $this->resolveSiteForTarget($target);

		return $this->resolveForOverride($targetSetting, $resolvedSite, $application);
	}

	/**
	 * Resolves the effective editing mode for a non-DbObject or namespace target
	 * carrying an explicit {@see EditingModeOverride} (e.g., FormDefinition or
	 * a Settings namespace) using the same 3-tier hierarchy.
	 */
	public function resolveForOverride(
		EditingModeOverride $targetSetting,
		?Site $site = null,
		?Application $application = null,
	): ResolvedEditingMode {
		$siteResolution = null !== $site ?
			$this->resolveForSite($site, $application) :
			$this->resolveWithoutSite($application);

		$targetEffective = $targetSetting->toEditingMode();
		if (null !== $targetEffective) {
			return new ResolvedEditingMode(
				effectiveMode: $targetEffective,
				source: 'target',
				targetSetting: $targetSetting,
				siteSetting: $siteResolution->siteSetting,
				applicationSetting: $siteResolution->applicationSetting,
			);
		}

		return new ResolvedEditingMode(
			effectiveMode: $siteResolution->effectiveMode,
			source: $siteResolution->source,
			targetSetting: EditingModeOverride::Inherit,
			siteSetting: $siteResolution->siteSetting,
			applicationSetting: $siteResolution->applicationSetting,
		);
	}

	private function resolveSiteForTarget(DbObject $target): ?Site
	{
		$targetSiteId = (int) $target->getSiteId();
		if ($targetSiteId > 0 && null !== $this->sites) {
			$found = $this->sites->find($targetSiteId);
			if ($found instanceof Site) {
				return $found;
			}
		}

		if (SiteRegistry::hasCurrent()) {
			return SiteRegistry::getCurrent();
		}

		return null;
	}

	private function resolveWithoutSite(?Application $application): ResolvedEditingMode
	{
		$app = $application ?? $this->defaultApplication();
		$appParsed = EditingMode::tryFromNullable($app?->getConfiguration()->get(self::CONFIG_KEY));
		$appSetting = $appParsed ?? EditingMode::Collaborative;

		return new ResolvedEditingMode(
			effectiveMode: $appSetting,
			source: null !== $appParsed ? 'application' : 'default',
			targetSetting: EditingModeOverride::Inherit,
			siteSetting: EditingModeOverride::Inherit,
			applicationSetting: $appSetting,
		);
	}

	private function defaultApplication(): ?Application
	{
		if (null === $this->applications) {
			return null;
		}
		$found = $this->applications->findOneBy([]);

		return $found instanceof Application ? $found : null;
	}
}
