<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Application;

/**
 * Resolves the canonical BCP 47 target locales for an asset's enrichment run.
 *
 * Precedence:
 * 1. Explicit plugin `localeOverrides` when non-empty.
 * 2. Granted `Site`s' `getSupportedContentLocales()` (plus `getDefaultLocale()`).
 * 3. `Application` `getSupportedContentLocales()` (plus `getDefaultLocale()`).
 * 4. `['en']` fallback.
 */
final readonly class TargetLocaleResolver
{
	/**
	 * @return list<string>
	 */
	public function resolve(AbstractDigitalAsset $asset, DamEnrichmentConfig $config, ?Application $application = null): array
	{
		$cap = max(1, $config->maxLocalesPerRun);

		if ([] !== $config->localeOverrides) {
			return array_slice($config->localeOverrides, 0, $cap);
		}

		$collected = [];
		foreach ($asset->getAccessSites() as $site) {
			$siteLocales = $site->getSupportedContentLocales();
			if (null !== $siteLocales) {
				foreach ($siteLocales as $locale) {
					$collected[(string) $locale] = true;
				}
			} elseif (null !== ($default = $site->getDefaultLocale())) {
				$collected[(string) $default] = true;
			}
		}

		if ([] === $collected && null !== $application) {
			$appLocales = $application->getSupportedContentLocales();
			if (null !== $appLocales) {
				foreach ($appLocales as $locale) {
					$collected[(string) $locale] = true;
				}
			}
			if ([] === $collected && null !== ($appDefault = $application->getDefaultLocale())) {
				$collected[(string) $appDefault] = true;
			}
		}

		if ([] === $collected) {
			$collected['en'] = true;
		}

		return array_slice(array_keys($collected), 0, $cap);
	}
}
