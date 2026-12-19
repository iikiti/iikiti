<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableRegistry;
use iikiti\Extension\BusinessLocations\Admin\BusinessLocationsAdminExtension;
use iikiti\Extension\BusinessLocations\Entity\Business;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\BusinessLocations\Repository\BusinessRepository;
use iikiti\Extension\BusinessLocations\Service\BusinessLocationSchemaBuilder;
use iikiti\Extension\BusinessLocations\Service\BusinessLocationValidator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(BusinessLocationsAdminExtension::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/business-locations')]
final readonly class BusinessLocationsAdminController
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private BusinessRepository $businesses,
		private BusinessLocationRepository $locations,
		private BusinessLocationValidator $validator,
		private BusinessLocationSchemaBuilder $schemaBuilder,
		private DynamicVariableRegistry $dynamicVariables,
		private AuditRecorder $audit,
	) {
	}

	#[Route('', name: 'api_admin_business_locations_index', methods: ['GET'])]
	public function index(): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();

		$businesses = $this->businesses->findForSite($siteId);
		$locations = $this->locations->findForSite($siteId);

		return new JsonResponse([
			'businesses' => array_map(fn (Business $b): array => [
				...$b->toArray(),
				'jsonLdPreview' => $this->schemaBuilder->buildBusinessNode($b),
			], $businesses),
			'locations' => array_map(fn (BusinessLocation $l): array => [
				...$l->toArray(),
				'jsonLdPreview' => $this->schemaBuilder->buildLocationNode($l),
			], $locations),
			'variables' => array_map(
				static fn (DynamicVariableDefinition $d): array => $d->toArray(),
				$this->dynamicVariables->allDefinitions($site),
			),
		]);
	}

	#[Route('/businesses', name: 'api_admin_business_create', methods: ['POST'])]
	public function createBusiness(Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$data = $this->decodeJson($request);
		try {
			$validated = $this->validator->validateBusiness($data);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$biz = new Business();
		$biz->setSiteId((int) $site->getId());
		$this->applyBusiness($biz, $validated);
		$this->entityManager->persist($biz);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'business_created',
			summary: sprintf('Created business "%s".', $biz->getCompanyName()),
			objectType: 'business',
			objectId: (int) ($biz->getId() ?? 0),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($biz->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/businesses/{id<\d+>}', name: 'api_admin_business_update', methods: ['PUT'])]
	public function updateBusiness(int $id, Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$biz = $this->businesses->find($id);
		if (!$biz instanceof Business || (int) $biz->getSiteId() !== (int) $site->getId()) {
			return new JsonResponse(['error' => 'Business not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = $this->decodeJson($request);
		try {
			$validated = $this->validator->validateBusiness($data);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->applyBusiness($biz, $validated);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'business_updated',
			summary: sprintf('Updated business "%s".', $biz->getCompanyName()),
			objectType: 'business',
			objectId: (int) ($biz->getId() ?? 0),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($biz->toArray());
	}

	#[Route('/businesses/{id<\d+>}', name: 'api_admin_business_delete', methods: ['DELETE'])]
	public function deleteBusiness(int $id): JsonResponse
	{
		$site = $this->requireSite();
		$biz = $this->businesses->find($id);
		if (!$biz instanceof Business || (int) $biz->getSiteId() !== (int) $site->getId()) {
			return new JsonResponse(['error' => 'Business not found.'], Response::HTTP_NOT_FOUND);
		}

		$name = $biz->getCompanyName();
		$this->entityManager->remove($biz);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'business_deleted',
			summary: sprintf('Deleted business "%s".', $name),
			objectType: 'business',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return new JsonResponse(['deleted' => true]);
	}

	#[Route('/locations', name: 'api_admin_location_create', methods: ['POST'])]
	public function createLocation(Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$data = $this->decodeJson($request);
		try {
			$validated = $this->validator->validateLocation($data);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$loc = new BusinessLocation();
		$loc->setSiteId((int) $site->getId());
		$this->applyLocation($loc, $validated);
		$this->entityManager->persist($loc);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'location_created',
			summary: sprintf('Created location "%s".', $loc->getLocationName()),
			objectType: 'business_location',
			objectId: (int) ($loc->getId() ?? 0),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($loc->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/locations/{id<\d+>}', name: 'api_admin_location_update', methods: ['PUT'])]
	public function updateLocation(int $id, Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$loc = $this->locations->find($id);
		if (!$loc instanceof BusinessLocation || (int) $loc->getSiteId() !== (int) $site->getId()) {
			return new JsonResponse(['error' => 'Location not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = $this->decodeJson($request);
		try {
			$validated = $this->validator->validateLocation($data);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->applyLocation($loc, $validated);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'location_updated',
			summary: sprintf('Updated location "%s".', $loc->getLocationName()),
			objectType: 'business_location',
			objectId: (int) ($loc->getId() ?? 0),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($loc->toArray());
	}

	#[Route('/locations/{id<\d+>}', name: 'api_admin_location_delete', methods: ['DELETE'])]
	public function deleteLocation(int $id): JsonResponse
	{
		$site = $this->requireSite();
		$loc = $this->locations->find($id);
		if (!$loc instanceof BusinessLocation || (int) $loc->getSiteId() !== (int) $site->getId()) {
			return new JsonResponse(['error' => 'Location not found.'], Response::HTTP_NOT_FOUND);
		}

		$name = $loc->getLocationName();
		$this->entityManager->remove($loc);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'location_deleted',
			summary: sprintf('Deleted location "%s".', $name),
			objectType: 'business_location',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return new JsonResponse(['deleted' => true]);
	}

	/** @param array<string, mixed> $v */
	private function applyBusiness(Business $b, array $v): void
	{
		$b->setSlug((string) $v['slug']);
		$b->setCompanyName((string) $v['companyName']);
		$b->setLegalName((string) $v['legalName']);
		$b->setAbbreviation((string) $v['abbreviation']);
		$b->setDbaName((string) $v['dbaName']);
		$b->setDescription((string) $v['description']);
		$b->setSchemaType((string) $v['schemaType']);
		$b->setIsPrimary((bool) $v['isPrimary']);
		$b->setLogoAssetId(is_int($v['logoAssetId']) ? $v['logoAssetId'] : null);
		$b->setWebsiteUrl((string) $v['websiteUrl']);
		$b->setPrimaryPhone((string) $v['primaryPhone']);
		$b->setPrimaryEmail((string) $v['primaryEmail']);
		$b->setPhones(is_array($v['phones']) ? array_values($v['phones']) : []);
		$b->setEmails(is_array($v['emails']) ? array_values($v['emails']) : []);
		$b->setAddress(is_array($v['address']) ? $v['address'] : []);
		$b->setSocialProfiles(is_array($v['socialProfiles']) ? array_values($v['socialProfiles']) : []);
		$b->setIdentifiers(is_array($v['identifiers']) ? $v['identifiers'] : []);
		$b->setFoundingDate((string) $v['foundingDate']);
		$b->setPriceRange((string) $v['priceRange']);
		$b->setCustomFields(is_array($v['customFields']) ? array_values($v['customFields']) : []);
	}

	/** @param array<string, mixed> $v */
	private function applyLocation(BusinessLocation $l, array $v): void
	{
		$l->setBusinessId(is_int($v['businessId']) ? $v['businessId'] : null);
		$l->setSlug((string) $v['slug']);
		$l->setLocationName((string) $v['locationName']);
		$l->setBranchCode((string) $v['branchCode']);
		$l->setSchemaType((string) $v['schemaType']);
		$l->setIsPrimary((bool) $v['isPrimary']);
		$l->setAddress(is_array($v['address']) ? $v['address'] : []);
		$l->setGeo(is_array($v['geo']) ? $v['geo'] : []);
		$l->setPrimaryPhone((string) $v['primaryPhone']);
		$l->setPrimaryEmail((string) $v['primaryEmail']);
		$l->setPhones(is_array($v['phones']) ? array_values($v['phones']) : []);
		$l->setEmails(is_array($v['emails']) ? array_values($v['emails']) : []);
		$l->setWebsiteUrl((string) $v['websiteUrl']);
		$l->setOpeningHours(is_array($v['openingHours']) ? array_values($v['openingHours']) : []);
		$l->setTimezone(is_string($v['timezone'] ?? null) ? $v['timezone'] : null);
		$l->setSpecialHours(is_array($v['specialHours'] ?? null) ? array_values($v['specialHours']) : []);
		$l->setServiceArea((string) $v['serviceArea']);
		$l->setPaymentAccepted((string) $v['paymentAccepted']);
		$l->setCurrenciesAccepted((string) $v['currenciesAccepted']);
		$l->setPriceRange((string) $v['priceRange']);
		$l->setImageAssetId(is_int($v['imageAssetId']) ? $v['imageAssetId'] : null);
		$l->setSameAs(is_array($v['sameAs']) ? array_values($v['sameAs']) : []);
		$l->setCustomFields(is_array($v['customFields']) ? array_values($v['customFields']) : []);
	}

	private function requireSite(): Site
	{
		if (!SiteRegistry::hasCurrent()) {
			throw new \RuntimeException('No active site context.');
		}

		return SiteRegistry::getCurrent();
	}

	/** @return array<string, mixed> */
	private function decodeJson(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
