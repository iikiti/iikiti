<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use Symfony\Component\HttpFoundation\Request;

interface GeoLocationResolverInterface
{
	public function resolve(Request $request): GeoLocation;
}
