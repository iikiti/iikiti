<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Service;

use iikiti\CMS\Entity\Object\Site;

/**
 * Reads and normalizes per-site `geo_routing` configuration stored on Site objects.
 */
final readonly class GeoSiteSettings
{
	/**
	 * @return array{
	 *     serverRoutingEnabled: bool,
	 *     bannerEnabled: bool,
	 *     bannerMessage: string,
	 *     countryLocaleMap: array<string, string>,
	 *     countryCurrencyMap: array<string, string>,
	 *     excludedPaths: list<string>,
	 * }
	 */
	public function forSite(Site $site): array
	{
		$config = $site->getConfiguration()->get('geo_routing');
		$raw = is_array($config) ? $config : [];

		$localeMap = [];
		if (isset($raw['countryLocaleMap']) && is_array($raw['countryLocaleMap'])) {
			foreach ($raw['countryLocaleMap'] as $country => $locale) {
				if (is_string($country) && is_string($locale)) {
					$cc = strtoupper(trim($country));
					$loc = trim($locale);
					if (1 === preg_match('/^[A-Z]{2}$/D', $cc) && '' !== $loc) {
						$localeMap[$cc] = $loc;
					}
				}
			}
		}

		$currencyMap = [];
		if (isset($raw['countryCurrencyMap']) && is_array($raw['countryCurrencyMap'])) {
			foreach ($raw['countryCurrencyMap'] as $country => $currency) {
				if (is_string($country) && is_string($currency)) {
					$cc = strtoupper(trim($country));
					$cur = strtoupper(trim($currency));
					if (1 === preg_match('/^[A-Z]{2}$/D', $cc) && 1 === preg_match('/^[A-Z]{3}$/D', $cur)) {
						$currencyMap[$cc] = $cur;
					}
				}
			}
		}

		$excludedPaths = [];
		if (isset($raw['excludedPaths']) && is_array($raw['excludedPaths'])) {
			foreach ($raw['excludedPaths'] as $path) {
				if (is_string($path) && str_starts_with(trim($path), '/')) {
					$excludedPaths[] = trim($path);
				}
			}
		}

		$bannerMessage = is_string($raw['bannerMessage'] ?? null) && '' !== trim($raw['bannerMessage']) ?
			trim($raw['bannerMessage']) :
			'It looks like you are visiting from a different region. Would you like to switch your language or currency?';

		return [
			'serverRoutingEnabled' => (bool) ($raw['serverRoutingEnabled'] ?? false),
			'bannerEnabled' => (bool) ($raw['bannerEnabled'] ?? false),
			'bannerMessage' => $bannerMessage,
			'countryLocaleMap' => $localeMap,
			'countryCurrencyMap' => $currencyMap,
			'excludedPaths' => $excludedPaths,
		];
	}
}
