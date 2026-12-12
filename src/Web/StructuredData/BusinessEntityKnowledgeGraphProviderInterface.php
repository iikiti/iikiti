<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StructuredData;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Core SPI allowing plugins (such as `iikiti-business-locations`) to supply
 * Organization / LocalBusiness Knowledge Graph nodes to `iikiti-content-optimization`
 * without cross-plugin concrete class coupling.
 */
#[AutoconfigureTag('iikiti.cms.business_kg_provider')]
interface BusinessEntityKnowledgeGraphProviderInterface
{
	/**
	 * @return array<string, mixed>|null
	 */
	public function resolveKnowledgeGraphNode(Site $site, string $kind, ?int $id, string $graphId): ?array;
}
