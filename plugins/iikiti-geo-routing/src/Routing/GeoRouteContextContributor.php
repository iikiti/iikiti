<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Routing;

use iikiti\CMS\Registry\AbstractRouteContextContributor;

/**
 * Allows the database-free `/_iikiti/geo/context` endpoint to run on Consumer
 * nodes without triggering full CMS page resolution or 503 guards.
 */
final class GeoRouteContextContributor extends AbstractRouteContextContributor
{
	/** @return list<string> */
	public function getConsumerProxyRoutes(): array
	{
		return [
			'iikiti_geo_public_context',
		];
	}

	/** @return list<string> */
	public function getMcpExcludedPathPrefixes(): array
	{
		return [
			'/_iikiti/geo/',
		];
	}
}
