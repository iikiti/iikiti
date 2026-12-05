<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Analytics;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by plugins (such as iikiti-forms-analytics) that define analytics
 * events, custom dimensions, and custom metrics for a site.
 */
#[AutoconfigureTag('iikiti.analytics.schema_contributor')]
interface AnalyticsSchemaContributorInterface
{
	public function getContributorKey(): string;

	/**
	 * @return list<AnalyticsDefinitionRequirement>
	 */
	public function getExpectedDefinitions(int $siteId): array;
}
