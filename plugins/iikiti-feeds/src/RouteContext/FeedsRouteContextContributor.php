<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\RouteContext;

use iikiti\CMS\Registry\AbstractRouteContextContributor;

final class FeedsRouteContextContributor extends AbstractRouteContextContributor
{
	public function getConsumerProxyRoutes(): array
	{
		return ['public_feed_rss', 'public_feed_atom', 'public_feed_named', 'public_podcast_show'];
	}

	public function getGuestTokenAllowedPathPrefixes(): array
	{
		return ['/api/public/feeds/'];
	}

	public function getMcpExcludedPathPrefixes(): array
	{
		return ['/api/public/feeds/'];
	}
}
