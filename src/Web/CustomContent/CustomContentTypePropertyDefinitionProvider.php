<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\CustomContent;

use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Plugin\ObjectPropertyDefinition;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionProviderInterface;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;

/**
 * Dynamically exposes {@see ObjectPropertyDefinition} entries for all
 * active {@see ContentTypeDefinition} schemas (`ct_<slug>`).
 */
final readonly class CustomContentTypePropertyDefinitionProvider implements ObjectPropertyDefinitionProviderInterface
{
	public function __construct(
		private ContentTypeDefinitionRepository $definitions,
	) {
	}

	#[\Override]
	public function getObjectPropertyDefinitions(): iterable
	{
		try {
			$all = $this->definitions->findAllWithProperties();
		} catch (\Throwable) {
			return;
		}

		foreach ($all as $ct) {
			$logicalType = $ct->getLogicalObjectType();
			$siteId = (int) $ct->getSiteId();
			foreach ($ct->getFieldSchema() as $field) {
				$name = (string) ($field['name'] ?? '');
				if ('' === $name) {
					continue;
				}
				$localized = (bool) ($field['localized'] ?? false);
				yield new ObjectPropertyDefinition(
					objectType: $logicalType,
					propertyName: $name,
					searchable: $localized && (bool) ($field['searchable'] ?? false),
					sortable: $localized && (bool) ($field['sortable'] ?? false),
					allowAnyLocale: $localized,
					siteId: $siteId,
				);
			}
		}
	}
}
