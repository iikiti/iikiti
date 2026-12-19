<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Controller\Api;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\BusinessLocations\BusinessLocationsBundle;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public read-only API exposing site-scoped business locations for storefronts and BOPIS.
 */
#[RequiresPlugin(BusinessLocationsBundle::PLUGIN_SLUG)]
#[Route('/api/business-locations')]
final class BusinessLocationsPublicController extends AbstractController
{
	public function __construct(
		private readonly BusinessLocationRepository $locationRepository,
	) {
	}

	#[Route('', name: 'api_business_locations_public_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->resolveSiteId();
		if (null === $siteId) {
			return $this->json(['error' => 'Site context is required.'], 400);
		}

		$locations = $this->locationRepository->findForSite($siteId);

		$response = $this->json([
			'locations' => array_map(fn (BusinessLocation $loc): array => $this->serializePublic($loc), $locations),
		]);
		$response->setPublic();
		$response->setMaxAge(60);
		$response->setVary(['Host', 'X-SITE-HOST'], false);

		return $response;
	}

	#[Route('/{id<\d+>}', name: 'api_business_locations_public_get', methods: ['GET'])]
	public function get(int $id): JsonResponse
	{
		$siteId = $this->resolveSiteId();
		if (null === $siteId) {
			return $this->json(['error' => 'Site context is required.'], 400);
		}

		$location = $this->locationRepository->find($id);
		if (!$location instanceof BusinessLocation || (int) $location->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Location not found.'], 404);
		}

		$response = $this->json($this->serializePublic($location));
		$response->setPublic();
		$response->setMaxAge(60);
		$response->setVary(['Host', 'X-SITE-HOST'], false);

		return $response;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializePublic(BusinessLocation $location): array
	{
		return [
			'id' => $location->getId(),
			'businessId' => $location->getBusinessId(),
			'slug' => $location->getSlug(),
			'locationName' => $location->getLocationName(),
			'branchCode' => $location->getBranchCode(),
			'schemaType' => $location->getSchemaType(),
			'isPrimary' => $location->isPrimary(),
			'address' => $location->getAddress(),
			'geo' => $location->getGeo(),
			'primaryPhone' => $location->getPrimaryPhone(),
			'primaryEmail' => $location->getPrimaryEmail(),
			'websiteUrl' => $location->getWebsiteUrl(),
			'openingHours' => $location->getOpeningHours(),
			'specialHours' => $location->getSpecialHours(),
			'timezone' => $location->getTimezone(),
			'serviceArea' => $location->getServiceArea(),
		];
	}

	private function resolveSiteId(): ?int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);

		return $siteId > 0 ? $siteId : null;
	}
}
