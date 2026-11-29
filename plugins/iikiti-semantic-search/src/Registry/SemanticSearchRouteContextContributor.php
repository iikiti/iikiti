<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Registry;

use iikiti\CMS\Registry\AbstractRouteContextContributor;

/**
 * Classifies semantic search admin endpoints as application-level settings
 * routes in the route context classifier.
 */
final class SemanticSearchRouteContextContributor extends AbstractRouteContextContributor
{
	public function getApplicationAdminSettingsPathPatterns(): array
	{
		return [
			'^/api/admin/plugins/iikiti-semantic-search/(?:config|test|backfill)$',
		];
	}
}
