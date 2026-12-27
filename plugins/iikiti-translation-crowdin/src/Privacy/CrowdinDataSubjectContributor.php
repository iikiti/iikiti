<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationCrowdin\Privacy;

use iikiti\CMS\Connectors\Privacy\AbstractConnectorDataSubjectContributor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\Extension\TranslationCrowdin\Connector\CrowdinTranslationConnector;

final readonly class CrowdinDataSubjectContributor extends AbstractConnectorDataSubjectContributor implements DataSubjectContributorInterface
{
	#[\Override]
	public function getContributorKey(): string
	{
		return 'iikiti-translation-crowdin.links';
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return CrowdinTranslationConnector::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Crowdin Translation Connector';
	}
}
