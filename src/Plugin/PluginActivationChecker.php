<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Service\Configuration;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Authoritative runtime checker for plugin activation across site and
 * application scopes.
 */
final class PluginActivationChecker implements ResetInterface
{
	private bool $fallbackAppResolved = false;

	private ?Application $fallbackApp = null;

	/** @phpstan-ignore constructor.unusedParameter */
	public function __construct(
		private readonly PluginRegistry $registry,
		SiteRegistry $siteRegistry,
		private readonly ?ApplicationRegistry $applicationRegistry = null,
		private readonly ?ApplicationRepository $applicationRepository = null,
	) {
	}

	public function isActive(string $slug, ?string $scope = null): bool
	{
		return $this->isActiveInternal($slug, $scope, null, null, []);
	}

	public function isActiveForSite(string $slug, ?Site $site = null): bool
	{
		return $this->isActiveForSiteInternal($slug, $site, []);
	}

	public function isActiveForApplication(string $slug, ?Application $application = null): bool
	{
		return $this->isActiveForApplicationInternal($slug, $application, []);
	}

	/**
	 * Used by AdminMenuRegistry to decide whether a plugin-owned admin screen
	 * or menu item should be visible in the current admin context.
	 */
	public function isActiveForAdmin(string $slug): bool
	{
		return $this->isActiveForAdminInternal($slug, []);
	}

	/**
	 * @param array<string, true> $visited
	 */
	private function isActiveInternal(
		string $slug,
		?string $scope,
		?Site $site,
		?Application $application,
		array $visited,
	): bool {
		if (isset($visited[$slug])) {
			return false;
		}
		$manifest = $this->registry->get($slug);
		if (null === $manifest) {
			return false;
		}

		$resolvedScope = $scope ?? $manifest->scope;

		return match ($resolvedScope) {
			PluginManifest::SCOPE_APPLICATION => $this->isActiveForApplicationInternal($slug, $application, $visited, $site),
			PluginManifest::SCOPE_BOTH => (null !== $site || $this->hasCurrentSite()) ?
				$this->isActiveForSiteInternal($slug, $site, $visited, $application) :
				$this->isActiveForApplicationInternal($slug, $application, $visited, $site),
			default => $this->isActiveForSiteInternal($slug, $site, $visited, $application),
		};
	}

	/**
	 * @param array<string, true> $visited
	 */
	private function isActiveForSiteInternal(
		string $slug,
		?Site $site,
		array $visited,
		?Application $application = null,
	): bool {
		if (isset($visited[$slug])) {
			return false;
		}
		$manifest = $this->registry->get($slug);
		if (null === $manifest) {
			return false;
		}

		$selfActive = PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode;
		if (!$selfActive) {
			$resolvedSite = $site ?? ($this->hasCurrentSite() ? SiteRegistry::getCurrent() : null);
			$selfActive = null === $resolvedSite ?
				PluginManifest::ACTIVATION_DEFAULT_ON === $manifest->activationMode :
				$this->isActiveOnConfiguration($manifest, $resolvedSite->getConfiguration());
		}

		if (!$selfActive) {
			return false;
		}

		return $this->areDependenciesActive($manifest, $site, $application, $visited);
	}

	/**
	 * @param array<string, true> $visited
	 */
	private function isActiveForApplicationInternal(
		string $slug,
		?Application $application,
		array $visited,
		?Site $site = null,
	): bool {
		if (isset($visited[$slug])) {
			return false;
		}
		$manifest = $this->registry->get($slug);
		if (null === $manifest) {
			return false;
		}

		$selfActive = PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode;
		if (!$selfActive) {
			$resolvedApp = $application;
			if (null === $resolvedApp && null !== $this->applicationRegistry && $this->hasCurrentSite()) {
				$resolvedApp = $this->applicationRegistry->findCurrent();
			}
			if (null === $resolvedApp && null !== $this->applicationRepository) {
				$resolvedApp = $this->resolveFallbackApplication();
			}

			$selfActive = null === $resolvedApp ?
				PluginManifest::ACTIVATION_DEFAULT_ON === $manifest->activationMode :
				$this->isActiveOnConfiguration($manifest, $resolvedApp->getConfiguration());
		}

		if (!$selfActive) {
			return false;
		}

		return $this->areDependenciesActive($manifest, $site, $application, $visited);
	}

	/**
	 * @param array<string, true> $visited
	 */
	private function isActiveForAdminInternal(string $slug, array $visited): bool
	{
		if (isset($visited[$slug])) {
			return false;
		}
		$manifest = $this->registry->get($slug);
		if (null === $manifest) {
			return false;
		}

		if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			return $this->isActiveForApplicationInternal($slug, null, $visited);
		}

		if (PluginManifest::SCOPE_BOTH === $manifest->scope) {
			if ($this->isActiveForApplicationInternal($slug, null, $visited)) {
				return true;
			}

			return $this->hasCurrentSite() && $this->isActiveForSiteInternal($slug, null, $visited);
		}

		if ($this->hasCurrentSite()) {
			return $this->isActiveForSiteInternal($slug, null, $visited);
		}

		if (PluginManifest::ACTIVATION_OPT_IN === $manifest->activationMode) {
			return false;
		}

		$nextVisited = $visited;
		$nextVisited[$slug] = true;
		foreach (array_keys($manifest->dependencies) as $dependencySlug) {
			if (!$this->isActiveForAdminInternal($dependencySlug, $nextVisited)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Verify that all declared plugin dependencies are registered and active
	 * under their own declared scopes.
	 *
	 * @param array<string, true> $visited
	 */
	private function areDependenciesActive(
		PluginManifest $manifest,
		?Site $site,
		?Application $application,
		array $visited,
	): bool {
		if ([] === $manifest->dependencies) {
			return true;
		}

		$nextVisited = $visited;
		$nextVisited[$manifest->slug] = true;

		foreach (array_keys($manifest->dependencies) as $dependencySlug) {
			if (!$this->isActiveInternal($dependencySlug, null, $site, $application, $nextVisited)) {
				return false;
			}
		}

		return true;
	}

	public function reset(): void
	{
		$this->fallbackAppResolved = false;
		$this->fallbackApp = null;
	}

	private function resolveFallbackApplication(): ?Application
	{
		if ($this->fallbackAppResolved) {
			return $this->fallbackApp;
		}
		$this->fallbackAppResolved = true;
		if (null === $this->applicationRepository) {
			return null;
		}
		try {
			$this->fallbackApp = $this->applicationRepository->findFirstWithProperties();
		} catch (\Throwable) {
			$this->fallbackApp = null;
		}

		return $this->fallbackApp;
	}

	private function hasCurrentSite(): bool
	{
		return SiteRegistry::isInitialized() && SiteRegistry::hasCurrent();
	}

	public function isActiveOnConfiguration(PluginManifest $manifest, Configuration $configuration): bool
	{
		if (PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode) {
			return true;
		}

		$inactive = $configuration->getInactivePlugins();
		if (in_array($manifest->slug, $inactive, true)) {
			return false;
		}

		if (PluginManifest::ACTIVATION_DEFAULT_ON === $manifest->activationMode) {
			return true;
		}

		return in_array($manifest->slug, $configuration->getActivePlugins(), true);
	}
}
