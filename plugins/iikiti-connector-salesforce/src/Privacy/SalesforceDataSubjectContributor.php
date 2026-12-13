<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Privacy;

use iikiti\CMS\Connectors\Privacy\AbstractConnectorDataSubjectContributor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\Extension\ConnectorSalesforce\ConnectorSalesforceBundle;

final readonly class SalesforceDataSubjectContributor extends AbstractConnectorDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-connector-salesforce.links';

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorSalesforceBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Salesforce CRM';
	}
}
