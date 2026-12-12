<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\StructuredData\BusinessEntityKnowledgeGraphProviderInterface;
use iikiti\Extension\BusinessLocations\Admin\BusinessLocationsAdminExtension;
use iikiti\Extension\BusinessLocations\Entity\Business;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\BusinessLocations\Repository\BusinessRepository;

/**
 * Bridge service allowing `iikiti-content-optimization` (Knowledge Graph,
 * LocalBusiness schema, etc.) to resolve site Businesses and Locations via
 * core {@see BusinessEntityKnowledgeGraphProviderInterface}.
 */
final readonly class BusinessEntityResolver implements BusinessEntityKnowledgeGraphProviderInterface
{
	public function __construct(
		private BusinessRepository $businesses,
		private BusinessLocationRepository $locations,
		private BusinessLocationSchemaBuilder $schemaBuilder,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function findBusiness(Site $site, ?int $id = null, ?string $slug = null): ?Business
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId < 1) {
			return null;
		}
		if (null !== $id) {
			$found = $this->businesses->find($id);

			return $found instanceof Business && (int) $found->getSiteId() === $siteId ? $found : null;
		}
		if (null !== $slug && '' !== trim($slug)) {
			return $this->businesses->findBySlugForSite($siteId, $slug);
		}

		return $this->businesses->findPrimaryForSite($siteId);
	}

	public function findLocation(Site $site, ?int $id = null, ?string $slug = null): ?BusinessLocation
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId < 1) {
			return null;
		}
		if (null !== $id) {
			$found = $this->locations->find($id);

			return $found instanceof BusinessLocation && (int) $found->getSiteId() === $siteId ? $found : null;
		}
		if (null !== $slug && '' !== trim($slug)) {
			return $this->locations->findBySlugForSite($siteId, $slug);
		}

		return $this->locations->findPrimaryForSite($siteId);
	}

	/** @return array<string, mixed>|null */
	public function resolveKnowledgeGraphNode(Site $site, string $kind, ?int $id, string $graphId): ?array
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(BusinessLocationsAdminExtension::PLUGIN_SLUG, $site)) {
			return null;
		}
		if ('business_location' === $kind) {
			$loc = $this->findLocation($site, $id);

			return null !== $loc ? $this->schemaBuilder->buildLocationNode($loc, $graphId) : null;
		}
		$biz = $this->findBusiness($site, $id);

		return null !== $biz ? $this->schemaBuilder->buildBusinessNode($biz, $graphId) : null;
	}
}
