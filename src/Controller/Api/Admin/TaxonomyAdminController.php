<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\TaxonomyRepository;
use iikiti\CMS\Repository\Object\TaxonomyTermRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_EDITOR')]
class TaxonomyAdminController extends AppController
{
	#[Route('/api/admin/taxonomies', name: 'api_admin_taxonomies_list', methods: ['GET'])]
	public function list(TaxonomyRepository $taxonomies, PermissionChecker $permissionChecker): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'Taxonomy', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$items = array_map(fn (Taxonomy $t): array => $this->serializeTaxonomy($t), $taxonomies->findAvailableForSite($siteId));

		return $this->json(['items' => $items]);
	}

	#[Route('/api/admin/taxonomies', name: 'api_admin_taxonomies_create', methods: ['POST'])]
	public function create(
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		TaxonomyService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'Taxonomy', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$payload = json_decode((string) $request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		$scope = (string) ($payload['scope'] ?? 'site');
		$siteId = 'global' === $scope ? 0 : (SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0);
		if (0 === $siteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can create global taxonomies.'], Response::HTTP_FORBIDDEN);
		}

		try {
			$rawSlug = is_string($payload['slug'] ?? null) && '' !== trim($payload['slug'])
				? $payload['slug']
				: (string) ($payload['label'] ?? '');
			$tax = $service->createTaxonomy(
				$siteId,
				(string) ($payload['label'] ?? ''),
				$rawSlug,
				(bool) ($payload['hierarchical'] ?? false),
				is_array($payload['objectTypes'] ?? null) ? array_values(array_map('strval', $payload['objectTypes'])) : [],
				$user,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializeTaxonomy($tax), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/taxonomies/{id}', name: 'api_admin_taxonomies_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function deleteTaxonomy(
		int $id,
		TaxonomyRepository $taxonomies,
		TaxonomyTermRepository $terms,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		$user = $this->getUser();
		$tax = $this->loadTaxonomy($taxonomies, $id);
		if (!$tax instanceof Taxonomy) {
			return $this->json(['error' => 'Taxonomy not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'Taxonomy', 'delete', $tax)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $tax->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete global taxonomies.'], Response::HTTP_FORBIDDEN);
		}

		$entityManager->getConnection()->transactional(static function () use ($entityManager, $terms, $tax, $id): void {
			foreach ($terms->findByTaxonomy($id, (int) $tax->getSiteId()) as $term) {
				$entityManager->remove($term);
			}
			$entityManager->remove($tax);
			$entityManager->flush();
		});

		return $this->json(['ok' => true, 'deleted' => $id]);
	}

	#[Route('/api/admin/taxonomies/{id}/terms', name: 'api_admin_taxonomy_terms_list', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function listTerms(
		int $id,
		TaxonomyRepository $taxonomies,
		TaxonomyTermRepository $terms,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'TaxonomyTerm', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$tax = $this->loadTaxonomy($taxonomies, $id);
		if (!$tax instanceof Taxonomy) {
			return $this->json(['error' => 'Taxonomy not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->json([
			'taxonomy' => $this->serializeTaxonomy($tax),
			'items' => array_map(fn (TaxonomyTerm $tt): array => $this->serializeTerm($tt), $terms->findByTaxonomy($id, (int) $tax->getSiteId())),
		]);
	}

	#[Route('/api/admin/taxonomies/{id}/terms', name: 'api_admin_taxonomy_terms_create', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function createTerm(
		int $id,
		Request $request,
		TaxonomyRepository $taxonomies,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		TaxonomyService $service,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'TaxonomyTerm', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$tax = $this->loadTaxonomy($taxonomies, $id);
		if (!$tax instanceof Taxonomy) {
			return $this->json(['error' => 'Taxonomy not found'], Response::HTTP_NOT_FOUND);
		}
		if (0 === (int) $tax->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can add terms to global taxonomies.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode((string) $request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$term = $service->createTerm(
				$tax,
				(string) ($payload['name'] ?? ''),
				is_string($payload['slug'] ?? null) ? $payload['slug'] : null,
				isset($payload['parentId']) && is_numeric($payload['parentId']) ? (int) $payload['parentId'] : null,
				is_numeric($payload['position'] ?? null) ? (int) $payload['position'] : 0,
				$user,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serializeTerm($term), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/taxonomy-terms/{termId}', name: 'api_admin_taxonomy_terms_delete', requirements: ['termId' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function deleteTerm(
		int $termId,
		Request $request,
		TaxonomyTermRepository $terms,
		TaxonomyService $service,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		$user = $this->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$term = $terms->find($termId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$term instanceof TaxonomyTerm || (0 !== (int) $term->getSiteId() && (int) $term->getSiteId() !== $siteId)) {
			return $this->json(['error' => 'Term not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'TaxonomyTerm', 'delete', $term)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $term->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete global terms.'], Response::HTTP_FORBIDDEN);
		}

		/** @var list<TaxonomyTerm> $children */
		$children = $terms->findBy(
			['parentId' => $termId, 'taxonomyId' => (int) $term->getTaxonomyId()],
			['position' => 'ASC', 'id' => 'ASC'],
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);
		if ([] !== $children && !$request->query->getBoolean('force')) {
			return $this->json([
				'error' => sprintf('Term has %d child term(s). Pass ?force=1 to reparent them and delete.', count($children)),
				'childrenCount' => count($children),
			], Response::HTTP_CONFLICT);
		}

		$newParentId = $term->getParentId();
		$entityManager->getConnection()->transactional(static function () use ($entityManager, $service, $term, $children, $newParentId): void {
			$entityManager->remove($term);
			$entityManager->flush();

			foreach ($children as $child) {
				$child->setParentId($newParentId);
				$service->syncTermPaths($child);
			}
		});

		return $this->json(['ok' => true, 'deleted' => $termId]);
	}

	#[Route('/api/admin/objects/{id}/terms', name: 'api_admin_object_terms_assign', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function assignTerms(
		int $id,
		Request $request,
		EntityManagerInterface $entityManager,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		TaxonomyService $service,
	): JsonResponse {
		$user = $this->getUser();
		$object = $entityManager->find(DbObject::class, $id);
		if (!$object instanceof DbObject) {
			return $this->json(['error' => 'Object not found'], Response::HTTP_NOT_FOUND);
		}
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$objectSiteId = (int) $object->getSiteId();
		if (0 !== $objectSiteId && $objectSiteId !== $siteId) {
			return $this->json(['error' => 'Object not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === $objectSiteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global object terms.'], Response::HTTP_FORBIDDEN);
		}
		$objectType = (new \ReflectionClass($object))->getShortName();
		if (!$permissionChecker->canAccess($user, $objectType, 'write', $object)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode((string) $request->getContent(), true);
		if (!is_array($payload) || !is_array($payload['termIds'] ?? null)) {
			return $this->json(['error' => 'Invalid JSON payload: termIds array required.'], Response::HTTP_BAD_REQUEST);
		}
		$termIds = array_values(array_map('intval', $payload['termIds']));
		$service->assignTermsToObject($object, $termIds);

		return $this->json(['ok' => true, 'termIds' => $service->getTermIdsForObject($id)]);
	}

	private function loadTaxonomy(TaxonomyRepository $taxonomies, int $id): ?Taxonomy
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$tax = $taxonomies->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$tax instanceof Taxonomy || (0 !== (int) $tax->getSiteId() && (int) $tax->getSiteId() !== $siteId)) {
			return null;
		}

		return $tax;
	}

	/** @return array<string, mixed> */
	private function serializeTaxonomy(Taxonomy $tax): array
	{
		return [
			'id' => (int) $tax->getId(),
			'label' => $tax->getLabel(),
			'slug' => $tax->getSlug(),
			'hierarchical' => $tax->isHierarchical(),
			'objectTypes' => $tax->getObjectTypes(),
			'siteId' => (int) $tax->getSiteId(),
			'isGlobal' => 0 === (int) $tax->getSiteId(),
		];
	}

	/** @return array<string, mixed> */
	private function serializeTerm(TaxonomyTerm $term): array
	{
		return [
			'id' => (int) $term->getId(),
			'taxonomyId' => $term->getTaxonomyId(),
			'parentId' => $term->getParentId(),
			'name' => $term->getName(),
			'slug' => $term->getSlug(),
			'path' => $term->getTermPath(),
			'position' => $term->getPosition(),
		];
	}
}
