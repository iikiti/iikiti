<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Resolver;

use iikiti\CMS\Geo\EuCountryList;
use iikiti\CMS\Geo\GeoLocation;
use Symfony\Component\HttpFoundation\Request;

/**
 * Extracts coarse country/region/continent from trusted CDN/reverse-proxy headers.
 *
 * Fails closed unless `$request->isFromTrustedProxy()` is true or explicit
 * deployment env `GEO_ROUTING_TRUST_HEADERS=1` is enabled.
 */
final readonly class TrustedHeaderGeoProvider
{
	/** @var array<string, true> */
	private const array IGNORED_COUNTRY_CODES = [
		'XX' => true, // Unknown
		'T1' => true, // Tor exit node
		'A1' => true, // Anonymous proxy
		'A2' => true, // Satellite provider
		'O1' => true, // Other country
	];

	/** @var array<string, array{country: string, region: string, continent?: string}> */
	private const array HEADER_SETS = [
		'cloudflare' => [
			'country' => 'CF-IPCountry',
			'region' => 'CF-Region-Code',
			'continent' => 'CF-IPContinent',
		],
		'cloudfront' => [
			'country' => 'CloudFront-Viewer-Country',
			'region' => 'CloudFront-Viewer-Country-Region',
		],
		'fastly' => [
			'country' => 'Fastly-Geo-Country',
			'region' => 'Fastly-Geo-Region',
		],
		'generic' => [
			'country' => 'X-Geo-Country',
			'region' => 'X-Geo-Region',
		],
	];

	public function __construct(
		private GeoAppSettings $settings,
	) {
	}

	public function resolve(Request $request): GeoLocation
	{
		return $this->resolveFromValues(
			static fn (string $name): ?string => $request->headers->get($name),
			$request->isFromTrustedProxy(),
		);
	}

	/**
	 * Resolves geo context from a header-getter closure (used by FirewallRequestContext
	 * without requiring a global Request instance).
	 *
	 * @param callable(string): ?string $headerGetter
	 */
	public function resolveFromValues(callable $headerGetter, bool $fromTrustedProxy): GeoLocation
	{
		if (!$fromTrustedProxy && !$this->settings->shouldTrustHeadersFromEnv()) {
			return GeoLocation::empty();
		}

		foreach ($this->settings->getHeaderPriority() as $providerKey) {
			$headers = self::HEADER_SETS[$providerKey] ?? null;
			if (null === $headers) {
				continue;
			}

			$rawCountry = $headerGetter($headers['country']);
			if (null === $rawCountry || '' === trim($rawCountry)) {
				continue;
			}

			$country = $this->normalizeCountry($rawCountry);
			if (null === $country) {
				// The configured edge provider explicitly emitted an unknown/special
				// code (e.g. Cloudflare T1/XX). Stop iterating so we never fall
				// through to lower-priority spoofable headers forwarded by the edge.
				return GeoLocation::empty();
			}

			$region = $this->normalizeRegion($headerGetter($headers['region']));
			$continent = null;
			if (isset($headers['continent'])) {
				$continent = $this->normalizeContinent($headerGetter($headers['continent']));
			}
			$continent ??= EuCountryList::countryToContinent($country);

			return new GeoLocation(
				country: $country,
				region: $region,
				continent: $continent,
				isEu: EuCountryList::isEu($country),
				source: 'header',
			);
		}

		return GeoLocation::empty();
	}

	private function normalizeCountry(?string $value): ?string
	{
		if (null === $value) {
			return null;
		}
		$code = strtoupper(trim($value));
		if (1 !== preg_match('/^[A-Z]{2}$/D', $code)) {
			return null;
		}
		if (isset(self::IGNORED_COUNTRY_CODES[$code])) {
			return null;
		}

		return $code;
	}

	private function normalizeRegion(?string $value): ?string
	{
		if (null === $value) {
			return null;
		}
		$code = strtoupper(trim($value));
		if (1 !== preg_match('/^[A-Z0-9-]{1,10}$/D', $code)) {
			return null;
		}

		return $code;
	}

	private function normalizeContinent(?string $value): ?string
	{
		if (null === $value) {
			return null;
		}
		$code = strtoupper(trim($value));
		if (!in_array($code, ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'], true)) {
			return null;
		}

		return $code;
	}
}
