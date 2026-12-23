<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use iikiti\CMS\Geo\GeoResolverInterface as CoreGeoResolverInterface;
use iikiti\CMS\Geo\NullGeoResolver;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves country and state/province via the shared core GeoResolverInterface
 * when available, falling back to standard CDN/proxy headers and env vars.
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

	public function __construct(
		private readonly ?CoreGeoResolverInterface $coreGeoResolver = null,
	) {
	}

	public function resolve(Request $request): GeoLocation
	{
		if (null !== $this->coreGeoResolver && !$this->coreGeoResolver instanceof NullGeoResolver) {
			$core = $this->coreGeoResolver->resolve($request);
			if (!$core->isEmpty()) {
				return new GeoLocation($core->country, $core->region, $core->source);
			}

			// When a real core resolver is active, respect its policy (e.g. mmdb_only
			// or empty header allowlist) and only fall back to env defaults.
			$envCountry = $this->env('CONSENT_DEFAULT_COUNTRY');
			$envRegion = $this->env('CONSENT_DEFAULT_REGION');
			if (null !== $envCountry) {
				return new GeoLocation($envCountry, $envRegion, 'env');
			}

			return new GeoLocation(null, null, 'none');
		}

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
