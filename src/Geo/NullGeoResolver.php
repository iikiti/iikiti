<?php

declare(strict_types=1);

namespace iikiti\CMS\Geo;

use Symfony\Component\HttpFoundation\Request;

/**
 * Default no-op resolver used when `iikiti-geo-routing` is not installed.
 */
final readonly class NullGeoResolver implements GeoResolverInterface
{
	public function resolve(Request $request): GeoLocation
	{
		return GeoLocation::empty();
	}

	public function resolveIp(string $ip): GeoLocation
	{
		return GeoLocation::empty();
	}
}
