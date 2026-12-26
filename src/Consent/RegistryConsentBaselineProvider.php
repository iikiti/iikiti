<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;

/**
 * Contributes consent declarations from {@see ConsentDeclarationRegistry} strictly
 * for plugins that are active on the target site (or application-active for
 * application-scoped plugins), preventing disabled plugins from falsely allowlisting
 * cookies or third-party origins.
 */
final readonly class RegistryConsentBaselineProvider implements ConsentBaselineProviderInterface
{
	public function __construct(
		private ConsentDeclarationRegistry $declarationRegistry,
		private PluginActivationChecker $activationChecker,
		private ?PluginRegistry $pluginRegistry = null,
		private ?SiteRepository $siteRepository = null,
	) {
	}

	#[\Override]
	public function provideForSite(int $siteId): ConsentBaselineSnapshot
	{
		$site = null;
		if ($siteId > 0 && null !== $this->siteRepository) {
			$site = $this->siteRepository->find($siteId);
		}

		$cookies = [];
		$storageKeys = [];
		$origins = [];
		$scriptPatterns = [];
		$embedPatterns = [];
		$services = [];

		foreach ($this->declarationRegistry->allByPlugin() as $pluginSlug => $declaration) {
			if (!$this->isPluginActiveForSite($pluginSlug, $site)) {
				continue;
			}

			foreach ($declaration->cookies as $cookie) {
				$cookies[] = $cookie->namePattern;
			}
			foreach ($declaration->storageKeys as $storageKey) {
				$storageKeys[] = [
					'storage' => $storageKey->storage,
					'pattern' => $storageKey->keyPattern,
				];
			}
			foreach ($declaration->services as $service) {
				foreach ($service->domains as $domain) {
					$origins[] = $domain;
				}
				foreach ($service->scriptPatterns as $pattern) {
					$scriptPatterns[] = $pattern;
				}
				foreach ($service->embedPatterns as $pattern) {
					$embedPatterns[] = $pattern;
				}
				$services[$service->serviceKey] = [
					'name' => $service->name,
					'category' => $service->category,
					'source' => 'plugin:'.$pluginSlug,
				];
			}
		}

		return new ConsentBaselineSnapshot(
			cookiePatterns: $cookies,
			storageKeyPatterns: $storageKeys,
			allowedOrigins: $origins,
			scriptPatterns: $scriptPatterns,
			embedPatterns: $embedPatterns,
			services: $services,
		);
	}

	private function isPluginActiveForSite(string $pluginSlug, ?\iikiti\CMS\Entity\Object\Site $site): bool
	{
		if ('core' === $pluginSlug) {
			return true;
		}

		if (null !== $this->pluginRegistry) {
			$manifests = $this->pluginRegistry->getManifests();
			$manifest = $manifests[$pluginSlug] ?? null;
			if (null !== $manifest && 'site' === $manifest->scope && null !== $site) {
				return $this->activationChecker->isActiveForSite($pluginSlug, $site);
			}
		}

		if (null !== $site) {
			return $this->activationChecker->isActiveForSite($pluginSlug, $site);
		}

		return $this->activationChecker->isActive($pluginSlug);
	}
}
