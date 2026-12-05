<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates consent declarations from tagged {@see ConsentDeclarationProviderInterface}
 * services and `plugin.json` `privacy` manifest sections.
 */
final class ConsentDeclarationRegistry
{
	/** @var array<string, ConsentPluginDeclaration>|null */
	private ?array $byPlugin = null;

	/**
	 * @param iterable<ConsentDeclarationProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.consent.declaration_provider')]
		private readonly iterable $providers = [],
		private readonly ?PluginRegistry $pluginRegistry = null,
	) {
	}

	/**
	 * @return array<string, ConsentPluginDeclaration>
	 */
	public function allByPlugin(): array
	{
		if (null !== $this->byPlugin) {
			return $this->byPlugin;
		}

		$merged = [];
		foreach ($this->providers as $provider) {
			$decl = $provider->getConsentDeclarations();
			$merged[$provider->getPluginSlug()] = $decl;
		}

		if (null !== $this->pluginRegistry) {
			foreach ($this->pluginRegistry->getManifests() as $manifest) {
				$fromManifest = $this->fromManifest($manifest);
				if (null === $fromManifest) {
					continue;
				}

				if (!isset($merged[$manifest->slug])) {
					$merged[$manifest->slug] = $fromManifest;
					continue;
				}

				$existing = $merged[$manifest->slug];
				$merged[$manifest->slug] = new ConsentPluginDeclaration(
					pluginSlug: $manifest->slug,
					cookies: [...$existing->cookies, ...$fromManifest->cookies],
					storageKeys: [...$existing->storageKeys, ...$fromManifest->storageKeys],
					services: [...$existing->services, ...$fromManifest->services],
				);
			}
		}

		$this->byPlugin = $merged;

		return $this->byPlugin;
	}

	/**
	 * @return list<CookieDeclaration>
	 */
	public function allCookies(): array
	{
		$cookies = [];
		foreach ($this->allByPlugin() as $decl) {
			foreach ($decl->cookies as $cookie) {
				$cookies[] = $cookie;
			}
		}

		return $cookies;
	}

	/**
	 * @return list<StorageKeyDeclaration>
	 */
	public function allStorageKeys(): array
	{
		$keys = [];
		foreach ($this->allByPlugin() as $decl) {
			foreach ($decl->storageKeys as $key) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * @return list<ServiceDeclaration>
	 */
	public function allServices(): array
	{
		$services = [];
		foreach ($this->allByPlugin() as $decl) {
			foreach ($decl->services as $service) {
				$services[] = $service;
			}
		}

		return $services;
	}

	public function matchCookie(string $cookieName): ?CookieDeclaration
	{
		foreach ($this->allCookies() as $cookie) {
			if ($cookie->matches($cookieName)) {
				return $cookie;
			}
		}

		return null;
	}

	private function fromManifest(PluginManifest $manifest): ?ConsentPluginDeclaration
	{
		$privacy = $manifest->privacy;
		if ([] === $privacy) {
			return null;
		}

		$cookies = [];
		foreach (($privacy['cookies'] ?? []) as $entry) {
			if (!is_array($entry) || !is_string($entry['name'] ?? null) || !is_string($entry['category'] ?? null)) {
				continue;
			}
			$cookies[] = new CookieDeclaration(
				namePattern: $entry['name'],
				category: $entry['category'],
				purpose: is_string($entry['purpose'] ?? null) ? $entry['purpose'] : 'Plugin cookie',
				serviceKey: is_string($entry['service_key'] ?? null) ? $entry['service_key'] : $manifest->slug,
				duration: is_string($entry['duration'] ?? null) ? $entry['duration'] : 'session',
				httpOnly: (bool) ($entry['http_only'] ?? false),
				sameSite: is_string($entry['same_site'] ?? null) ? $entry['same_site'] : 'Lax',
			);
		}

		$services = [];
		$externalDomains = array_values(array_filter(
			is_array($privacy['external_domains'] ?? null) ? $privacy['external_domains'] : [],
			static fn (mixed $d): bool => is_string($d) && '' !== trim($d),
		));
		if ([] !== $externalDomains) {
			$categories = is_array($privacy['categories'] ?? null) ? $privacy['categories'] : [];
			$primaryCategory = is_string($categories[0] ?? null) ? $categories[0] : ConsentCategory::FUNCTIONAL;
			$services[] = new ServiceDeclaration(
				serviceKey: $manifest->slug,
				name: $manifest->name,
				category: $primaryCategory,
				domains: $externalDomains,
			);
		}

		if ([] === $cookies && [] === $services) {
			return null;
		}

		return new ConsentPluginDeclaration(
			pluginSlug: $manifest->slug,
			cookies: $cookies,
			services: $services,
		);
	}
}
