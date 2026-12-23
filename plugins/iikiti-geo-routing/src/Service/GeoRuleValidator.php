<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;

/**
 * Validates and normalizes GeoRoutingRule payloads before persistence.
 */
final class GeoRuleValidator
{
	/** @var list<string> */
	private const array VALID_CONTINENTS = ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'];

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array{
	 *     name: string,
	 *     enabled: bool,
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
	 * }
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateAndNormalize(array $input): array
	{
		$name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
		if ('' === $name || strlen($name) > 120) {
			throw new \InvalidArgumentException('Rule name must be between 1 and 120 characters.');
		}

		$countries = $this->normalizeCodeList($input['matchCountries'] ?? [], '/^[A-Z]{2}$/D', 'country');
		$regions = $this->normalizeCodeList($input['matchRegions'] ?? [], '/^[A-Z]{2}-[A-Z0-9-]{1,10}$/D', 'region');
		$continents = $this->normalizeCodeList($input['matchContinents'] ?? [], '/^[A-Z]{2}$/D', 'continent');
		foreach ($continents as $continent) {
			if (!in_array($continent, self::VALID_CONTINENTS, true)) {
				throw new \InvalidArgumentException(sprintf('Invalid continent code "%s".', $continent));
			}
		}

		$matchEu = null;
		if (array_key_exists('matchEu', $input) && null !== $input['matchEu']) {
			if (!is_bool($input['matchEu'])) {
				throw new \InvalidArgumentException('matchEu must be a boolean or null.');
			}
			$matchEu = $input['matchEu'];
		}

		if ([] === $countries && [] === $regions && [] === $continents && null === $matchEu) {
			throw new \InvalidArgumentException('At least one geo criterion (countries, regions, continents, or matchEu) is required.');
		}

		$pathMatchType = is_string($input['pathMatchType'] ?? null) ? strtolower(trim($input['pathMatchType'])) : GeoRoutingRule::PATH_PREFIX;
		if (!in_array($pathMatchType, GeoRoutingRule::VALID_PATH_MATCH_TYPES, true)) {
			throw new \InvalidArgumentException('pathMatchType must be "prefix" or "exact".');
		}

		$pathPattern = is_string($input['pathPattern'] ?? null) && '' !== trim($input['pathPattern']) ? trim($input['pathPattern']) : '/';
		if (!str_starts_with($pathPattern, '/') || strlen($pathPattern) > 512) {
			throw new \InvalidArgumentException('pathPattern must start with "/" and be at most 512 characters.');
		}

		$actionType = is_string($input['actionType'] ?? null) ? strtolower(trim($input['actionType'])) : GeoRoutingRule::ACTION_SUGGEST;
		if (!in_array($actionType, GeoRoutingRule::VALID_ACTION_TYPES, true)) {
			throw new \InvalidArgumentException('actionType must be "redirect", "suggest", or "block".');
		}

		$targetUrl = is_string($input['targetUrl'] ?? null) && '' !== trim($input['targetUrl']) ? trim($input['targetUrl']) : null;
		$statusCode = isset($input['statusCode']) && is_numeric($input['statusCode']) ? (int) $input['statusCode'] : 302;

		if (GeoRoutingRule::ACTION_REDIRECT === $actionType) {
			if (null === $targetUrl) {
				throw new \InvalidArgumentException('Redirect rules require a targetUrl.');
			}
			$this->assertSafeRedirectTarget($targetUrl);
			if (!in_array($statusCode, GeoRoutingRule::VALID_REDIRECT_STATUS_CODES, true)) {
				throw new \InvalidArgumentException('Redirect statusCode must be 302 or 307 (permanent 301 redirects are disallowed for geo-routing).');
			}
		} elseif (GeoRoutingRule::ACTION_BLOCK === $actionType) {
			if (!in_array($statusCode, GeoRoutingRule::VALID_BLOCK_STATUS_CODES, true)) {
				$statusCode = 451;
			}
			$targetUrl = null;
		} else {
			$statusCode = 200;
			if (null !== $targetUrl) {
				$this->assertSafeRedirectTarget($targetUrl);
			}
		}

		$suggestedLocale = is_string($input['suggestedLocale'] ?? null) && '' !== trim($input['suggestedLocale']) ? trim($input['suggestedLocale']) : null;
		if (null !== $suggestedLocale && strlen($suggestedLocale) > 35) {
			throw new \InvalidArgumentException('suggestedLocale must be at most 35 characters.');
		}

		$suggestedCurrency = is_string($input['suggestedCurrency'] ?? null) && '' !== trim($input['suggestedCurrency']) ? strtoupper(trim($input['suggestedCurrency'])) : null;
		if (null !== $suggestedCurrency && 1 !== preg_match('/^[A-Z]{3}$/D', $suggestedCurrency)) {
			throw new \InvalidArgumentException('suggestedCurrency must be a 3-letter ISO currency code.');
		}

		$bannerMessage = is_string($input['bannerMessage'] ?? null) && '' !== trim($input['bannerMessage']) ? trim($input['bannerMessage']) : null;
		if (null !== $bannerMessage && strlen($bannerMessage) > 500) {
			throw new \InvalidArgumentException('bannerMessage must be at most 500 characters.');
		}

		return [
			'name' => $name,
			'enabled' => (bool) ($input['enabled'] ?? true),
			'priority' => is_numeric($input['priority'] ?? null) ? (int) $input['priority'] : 100,
			'matchCountries' => $countries,
			'matchRegions' => $regions,
			'matchContinents' => $continents,
			'matchEu' => $matchEu,
			'negateGeo' => (bool) ($input['negateGeo'] ?? false),
			'pathPattern' => $pathPattern,
			'pathMatchType' => $pathMatchType,
			'actionType' => $actionType,
			'targetUrl' => $targetUrl,
			'statusCode' => $statusCode,
			'suggestedLocale' => $suggestedLocale,
			'suggestedCurrency' => $suggestedCurrency,
			'bannerMessage' => $bannerMessage,
			'preserveQueryString' => (bool) ($input['preserveQueryString'] ?? true),
		];
	}

	private function assertSafeRedirectTarget(string $targetUrl): void
	{
		if (str_contains($targetUrl, "\r") || str_contains($targetUrl, "\n") || str_contains($targetUrl, "\0")) {
			throw new \InvalidArgumentException('targetUrl contains invalid control characters.');
		}
		if (str_starts_with($targetUrl, '//')) {
			throw new \InvalidArgumentException('Protocol-relative targetUrl values are not allowed.');
		}
		if (str_starts_with($targetUrl, '/')) {
			if (!UriHelper::isSafeInternalPath($targetUrl)) {
				throw new \InvalidArgumentException('targetUrl must be a safe internal path starting with "/".');
			}

			return;
		}
		if (null === UriHelper::parseAbsoluteAuthorityUrl($targetUrl, allowedSchemes: ['https'], allowCredentials: false)) {
			throw new \InvalidArgumentException('targetUrl must be a relative path starting with "/" or a valid HTTPS URL without credentials.');
		}
	}

	/**
	 * @return list<string>
	 */
	private function normalizeCodeList(mixed $raw, string $pattern, string $label): array
	{
		if (!is_array($raw)) {
			throw new \InvalidArgumentException(sprintf('Geo %s filter must be a list of strings.', $label));
		}
		$out = [];
		foreach ($raw as $entry) {
			if (!is_string($entry)) {
				throw new \InvalidArgumentException(sprintf('Geo %s filter entries must be strings.', $label));
			}
			$code = strtoupper(trim($entry));
			if (1 !== preg_match($pattern, $code)) {
				throw new \InvalidArgumentException(sprintf('Invalid geo %s code "%s".', $label, $code));
			}
			if (!in_array($code, $out, true)) {
				$out[] = $code;
			}
		}

		if (count($out) > 256) {
			throw new \InvalidArgumentException(sprintf('Geo %s filter supports at most 256 entries.', $label));
		}

		return $out;
	}
}
