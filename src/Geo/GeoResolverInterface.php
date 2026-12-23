<?php

declare(strict_types=1);

namespace iikiti\CMS\Geo;

use Symfony\Component\HttpFoundation\Request;

/**
 * Shared contract for privacy-safe coarse visitor country/region resolution.
 *
 * Core ships {@see NullGeoResolver}; the `iikiti-geo-routing` plugin overrides
 * this alias with its composite trusted-header + local MaxMind GeoLite2 resolver.
 */
interface GeoResolverInterface
{
	public function resolve(Request $request): GeoLocation;

	public function resolveIp(string $ip): GeoLocation;
}
