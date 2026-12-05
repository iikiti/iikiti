<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves country and state/province from standard CDN/proxy headers
 * (Cloudflare, CloudFront, Fastly, X-Geo-*), falling back to env vars.
 */
final class HeaderGeoLocationResolver implements GeoLocationResolverInterface
{
	private const COUNTRY_HEADERS = [
		'CF-IPCountry',
		'CloudFront-Viewer-Country',
		'Fastly-Geo-Country',
		'X-Geo-Country',
	];

	private const REGION_HEADERS = [
		'CF-Region-Code',
		'CloudFront-Viewer-Country-Region',
		'Fastly-Geo-Region',
		'X-Geo-Region',
	];

	public function resolve(Request $request): GeoLocation
	{
		$trustHeaders = $request->isFromTrustedProxy() || '1' === $this->env('CONSENT_TRUST_GEO_HEADERS');
		if ($trustHeaders) {
			$country = $this->firstHeader($request, self::COUNTRY_HEADERS);
			$region = $this->firstHeader($request, self::REGION_HEADERS);

			if (null !== $country && 'XX' !== $country && 'T1' !== $country) {
				return new GeoLocation($country, $region, 'header');
			}
		}

		$envCountry = $this->env('CONSENT_DEFAULT_COUNTRY');
		$envRegion = $this->env('CONSENT_DEFAULT_REGION');
		if (null !== $envCountry) {
			return new GeoLocation($envCountry, $envRegion, 'env');
		}

		return new GeoLocation(null, null, 'none');
	}

	/** @param list<string> $names */
	private function firstHeader(Request $request, array $names): ?string
	{
		foreach ($names as $name) {
			$val = $request->headers->get($name);
			if (is_string($val) && '' !== trim($val)) {
				return strtoupper(trim($val));
			}
		}

		return null;
	}

	private function env(string $key): ?string
	{
		$val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
		if (!is_string($val) || '' === trim($val)) {
			return null;
		}

		return strtoupper(trim($val));
	}
}
