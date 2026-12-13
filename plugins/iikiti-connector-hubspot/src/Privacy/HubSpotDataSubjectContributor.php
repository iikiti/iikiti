<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Privacy;

use iikiti\CMS\Connectors\Privacy\AbstractConnectorDataSubjectContributor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\Extension\ConnectorHubSpot\ConnectorHubSpotBundle;

final readonly class HubSpotDataSubjectContributor extends AbstractConnectorDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-connector-hubspot.links';

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorHubSpotBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'HubSpot CRM';
	}
}
