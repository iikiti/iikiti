<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationDeepL\Privacy;

use iikiti\CMS\Connectors\Privacy\AbstractConnectorDataSubjectContributor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\Extension\TranslationDeepL\Connector\DeepLTranslationConnector;

final readonly class DeepLDataSubjectContributor extends AbstractConnectorDataSubjectContributor implements DataSubjectContributorInterface
{
	#[\Override]
	public function getContributorKey(): string
	{
		return 'iikiti-translation-deepl.links';
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return DeepLTranslationConnector::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'DeepL Translation Connector';
	}
}
