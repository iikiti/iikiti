<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Routing;

use iikiti\CMS\Registry\AbstractRouteContextContributor;

/**
 * Marks `/plugin-assets/iikiti-fonts/f/{token}.woff2` as a Consumer-mode proxy
 * route so the DB-less Consumer runtime forwards requests to the API runtime
 * instead of failing with HTTP 503.
 */
final class FontsRouteContextContributor extends AbstractRouteContextContributor
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getConsumerProxyRoutes(): array
	{
		return ['iikiti_fonts_asset'];
	}
}
