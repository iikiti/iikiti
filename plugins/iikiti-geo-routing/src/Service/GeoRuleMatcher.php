<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Service;

use iikiti\CMS\Geo\GeoLocation;
use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;

/**
 * Pure, deterministic matcher for compiled geo-routing rules.
 *
 * Fails closed: an empty GeoLocation never matches a geo rule (even when
 * `negateGeo` is true) so unresolved visitors are not unexpectedly redirected
 * or blocked.
 */
final readonly class GeoRuleMatcher
{
	/**
	 * @param list<array{
	 *     id: int,
	 *     name: string,
	 *     priority: int,
	 *     matchCountries: list<string>,
	 *     matchRegions: list<string>,
	 *     matchContinents: list<string>,
	 *     matchEu: ?bool,
	 *     negateGeo: bool,
	 *     pathPattern: string,
	 *     pathMatchType: string,
	 *     actionType: string,
	 *     targetUrl: ?string,
	 *     statusCode: int,
	 *     suggestedLocale: ?string,
	 *     suggestedCurrency: ?string,
	 *     bannerMessage: ?string,
	 *     preserveQueryString: bool,
	 * }> $rules
	 * @param list<string>|null $actionTypes
	 *
	 * @return array<string, mixed>|null
	 */
	public function match(array $rules, string $path, GeoLocation $geo, ?array $actionTypes = null): ?array
	{
		if ($geo->isEmpty()) {
			return null;
		}

		foreach ($rules as $rule) {
			if (null !== $actionTypes && !in_array($rule['actionType'], $actionTypes, true)) {
				continue;
			}
			if (!$this->matchesPath($path, $rule['pathPattern'], $rule['pathMatchType'])) {
				continue;
			}
			if ($this->matchesGeo($geo, $rule)) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * @param array{
	 *     matchCountries: list<string>,
	 *     matchRegions: list<string>,
	 *     matchContinents: list<string>,
	 *     matchEu: ?bool,
	 *     negateGeo: bool,
	 * } $rule
	 */
	public function matchesGeo(GeoLocation $geo, array $rule): bool
	{
		if ($geo->isEmpty()) {
			return false;
		}

		$matched = false;
		$country = strtoupper((string) $geo->country);
		$regionKey = $geo->getRegionKey();
		$continent = null !== $geo->continent ? strtoupper($geo->continent) : null;

		if ([] !== $rule['matchCountries'] && in_array($country, $rule['matchCountries'], true)) {
			$matched = true;
		}
		if (!$matched && [] !== $rule['matchRegions'] && null !== $regionKey && in_array($regionKey, $rule['matchRegions'], true)) {
			$matched = true;
		}
		if (!$matched && [] !== $rule['matchContinents'] && null !== $continent && in_array($continent, $rule['matchContinents'], true)) {
			$matched = true;
		}
		if (!$matched && null !== $rule['matchEu'] && $geo->isEu === $rule['matchEu']) {
			$matched = true;
		}

		return $rule['negateGeo'] ? !$matched : $matched;
	}

	private function matchesPath(string $path, string $pattern, string $matchType): bool
	{
		if (GeoRoutingRule::PATH_EXACT === $matchType) {
			return $path === $pattern;
		}

		if ('/' === $pattern) {
			return str_starts_with($path, '/');
		}

		return $path === $pattern || str_starts_with($path, rtrim($pattern, '/').'/');
	}
}
