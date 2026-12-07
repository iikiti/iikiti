<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Service;

use iikiti\Extension\EcommerceShipping\Entity\ShippingZone;

/**
 * Deterministic, zero-regex regional shipping zone resolver:
 * specificity order: postal > state > country > fallback.
 */
final class ShippingZoneResolver
{
	/**
	 * @param list<ShippingZone> $zones
	 */
	public function resolve(array $zones, string $country, ?string $state = null, ?string $postalCode = null): ?ShippingZone
	{
		$normCountry = strtoupper(trim($country));
		$normState = null !== $state ? strtoupper(trim($state)) : null;
		$normPostal = null !== $postalCode ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $postalCode)) : null;

		$bestPostal = null;
		$bestPostalLen = -1;
		$bestState = null;
		$bestCountry = null;
		$fallback = null;

		foreach ($zones as $zone) {
			$countries = $zone->getCountriesJson();
			$countryMatches = [] === $countries || in_array($normCountry, $countries, true);

			if (null !== $normPostal && '' !== $normPostal && $countryMatches) {
				foreach ($zone->getPostalPrefixesJson() as $prefix) {
					if ('' !== $prefix && str_starts_with($normPostal, $prefix) && strlen($prefix) > $bestPostalLen) {
						$bestPostal = $zone;
						$bestPostalLen = strlen($prefix);
					}
				}
			}

			if (null === $bestState && null !== $normState && '' !== $normState) {
				$statesMap = $zone->getStatesJson();
				if (isset($statesMap[$normCountry]) && in_array($normState, $statesMap[$normCountry], true)) {
					$bestState = $zone;
				}
			}

			if (null === $bestCountry && in_array($normCountry, $countries, true) && [] === $zone->getStatesJson() && [] === $zone->getPostalPrefixesJson()) {
				$bestCountry = $zone;
			}

			if (null === $fallback && $zone->isFallback()) {
				$fallback = $zone;
			}
		}

		return $bestPostal ?? $bestState ?? $bestCountry ?? $fallback;
	}
}
