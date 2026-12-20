<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_EDITOR')]
class CustomContentEntryAdminController extends AppController
{
	#[Route('/api/admin/content-entries/{typeSlug}', name: 'api_admin_content_entries_list', requirements: ['typeSlug' => '[a-z][a-z0-9_]{1,60}'], methods: ['GET'])]
	public function list(
		string $typeSlug,
		Request $request,
		ContentTypeDefinitionRepository $defs,
		CustomContentEntryRepository $entries,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'CustomContentEntry', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $defs->findBySlugForSite($typeSlug, $siteId);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}

		$page = max(1, $request->query->getInt('page', 1));
		$itemsPerPage = min(100, max(1, $request->query->getInt('itemsPerPage', 50)));
		$list = $entries->findByContentTypeSlug($typeSlug, $siteId);
		$totalItems = count($list);
		$paged = array_slice($list, ($page - 1) * $itemsPerPage, $itemsPerPage);

		return $this->json([
			'contentType' => [
				'slug' => $ct->getSlug(),
				'label' => $ct->getLabel(),
				'pluralLabel' => $ct->getPluralLabel(),
				'fields' => $ct->getFieldSchema(),
				'hasPublicRoutes' => $ct->hasPublicRoutes(),
				'routePrefix' => $ct->getRoutePrefix(),
				'isPublishable' => $ct->isPublishableType(),
			],
			'items' => array_map(fn (CustomContentEntry $e): array => $this->serialize($e, $ct), $paged),
			'totalItems' => $totalItems,
			'page' => $page,
			'itemsPerPage' => $itemsPerPage,
		]);
	}

	#[Route('/api/admin/content-entries/{typeSlug}', name: 'api_admin_content_entries_create', requirements: ['typeSlug' => '[a-z][a-z0-9_]{1,60}'], methods: ['POST'])]
	public function create(
		string $typeSlug,
		Request $request,
		ContentTypeDefinitionRepository $defs,
		PermissionChecker $permissionChecker,
		CustomContentEntryValidator $validator,
		ReservedRoutePrefixRegistry $reservedPrefixes,
		DatabaseTableNameResolver $tableNames,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'CustomContentEntry', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $defs->findBySlugForSite($typeSlug, $siteId);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}
		$title = trim((string) ($payload['title'] ?? ''));
		if ('' === $title) {
			return $this->json(['error' => 'Title is required.'], Response::HTTP_BAD_REQUEST);
		}
		$rawSlug = is_string($payload['slug'] ?? null) ? trim($payload['slug'], " \t\n\r\0\x0B/") : '';
		$slug = strtolower('' !== $rawSlug ? $rawSlug : $this->slugify($title));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/', $slug)) {
			return $this->json(['error' => 'Invalid slug format.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$cleanValues = $validator->validateAndSanitizeEntryValues($ct, is_array($payload['values'] ?? null) ? $payload['values'] : [], $siteId);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$entry = new CustomContentEntry();
		$entry->setProperties(new ArrayCollection());
		$entry->setSiteId($siteId);
		$entry->setCreatorId((int) ($user->getId() ?? 0));
		$entry->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$entry->setContentTypeSlug($typeSlug);
		$entry->setSlug($slug);
		$entry->setTitle($title);
		if (!$ct->isPublishableType()) {
			$entry->setIsPublished(true);
			$entry->setPublishState('published');
		}
		foreach ($cleanValues as $fieldName => $fieldValue) {
			if (null !== $fieldValue) {
				$entry->setProperty($fieldName, $fieldValue);
			}
		}

		$path = null;
		if ($ct->hasPublicRoutes()) {
			$prefix = trim($ct->getRoutePrefix() ?? '', '/');
			$path = '' !== $prefix ? $prefix.'/'.$slug : $slug;
			if ($reservedPrefixes->isReserved($path)) {
				return $this->json(['error' => sprintf('Route path "%s" uses a reserved prefix.', $path)], Response::HTTP_BAD_REQUEST);
			}
			$entry->setPath($path);
		}

		if (null !== $path && strlen($path) > 512) {
			return $this->json(['error' => 'Route path exceeds 512 characters.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$conflictError = $entityManager->getConnection()->transactional(static function () use ($entityManager, $tableNames, $entry, $path, $siteId, $typeSlug, $slug): ?string {
				if (null !== $path) {
					$pageCollision = $entityManager->getConnection()->fetchOne(
						$tableNames->qualifySql('SELECT 1 FROM page_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
						['siteId' => $siteId, 'path' => $path],
					);
					if (false !== $pageCollision) {
						return sprintf('Route path "%s" conflicts with an existing page.', $path);
					}
				} else {
					$slugCollision = $entityManager->getConnection()->fetchOne(
						$tableNames->qualifySql("SELECT 1 FROM object_lookup WHERE site_id = :siteId AND type = 'customcontententry' AND cce_content_type_slug = :typeSlug AND cce_slug = :slug LIMIT 1"),
						['siteId' => $siteId, 'typeSlug' => $typeSlug, 'slug' => $slug],
					);
					if (false !== $slugCollision) {
						return sprintf('Slug "%s" is already in use for content type "%s".', $slug, $typeSlug);
					}
				}

				$entityManager->persist($entry);
				$entityManager->flush();
				if (null !== $path) {
					$entityManager->getConnection()->executeStatement(
						$tableNames->qualifySql('INSERT INTO custom_content_route_paths (site_id, entry_id, path) VALUES (:siteId, :entryId, :path)'),
						['siteId' => $siteId, 'entryId' => (int) $entry->getId(), 'path' => $path],
					);
				}

				return null;
			});
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => sprintf('Route path "%s" is already in use.', (string) $path)], Response::HTTP_CONFLICT);
		}

		if (null !== $conflictError) {
			return $this->json(['error' => $conflictError], Response::HTTP_CONFLICT);
		}

		return $this->json($this->serialize($entry, $ct), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/content-entries/{typeSlug}/{id}', name: 'api_admin_content_entries_get', requirements: ['typeSlug' => '[a-z][a-z0-9_]{1,60}', 'id' => '\d+'], methods: ['GET'])]
	public function getEntry(
		string $typeSlug,
		int $id,
		ContentTypeDefinitionRepository $contentTypes,
		CustomContentEntryRepository $entries,
		PermissionChecker $permissionChecker,
	): JsonResponse {
		$user = $this->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $contentTypes->findBySlugForSite($typeSlug, $siteId);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		$entry = $entries->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId || $entry->getContentTypeSlug() !== $typeSlug) {
			return $this->json(['error' => 'Entry not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'CustomContentEntry', 'read', $entry)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		return $this->json($this->serialize($entry, $ct));
	}

	#[Route('/api/admin/content-entries/{typeSlug}/{id}', name: 'api_admin_content_entries_update', requirements: ['typeSlug' => '[a-z][a-z0-9_]{1,60}', 'id' => '\d+'], methods: ['PUT', 'PATCH'])]
	public function updateEntry(
		string $typeSlug,
		int $id,
		Request $request,
		ContentTypeDefinitionRepository $contentTypes,
		CustomContentEntryRepository $entries,
		PermissionChecker $permissionChecker,
		CustomContentEntryValidator $validator,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		$user = $this->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $contentTypes->findBySlugForSite($typeSlug, $siteId);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		$entry = $entries->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId || $entry->getContentTypeSlug() !== $typeSlug) {
			return $this->json(['error' => 'Entry not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'CustomContentEntry', 'write', $entry)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}
		if (is_string($payload['title'] ?? null) && '' !== trim($payload['title'])) {
			$entry->setTitle(trim($payload['title']));
		}
		if (is_array($payload['values'] ?? null)) {
			$valuesToValidate = $payload['values'];
			if ('PATCH' === $request->getMethod()) {
				$existingValues = [];
				foreach ($ct->getFieldSchema() as $field) {
					$fieldName = (string) ($field['name'] ?? '');
					if ('' === $fieldName) {
						continue;
					}
					$existingProp = $entry->getProperties()->get($fieldName);
					if (null !== $existingProp && null !== $existingProp->getValue()) {
						$existingValues[$fieldName] = $existingProp->getValue();
					}
				}
				$valuesToValidate = array_merge($existingValues, $valuesToValidate);
			}

			try {
				$cleanValues = $validator->validateAndSanitizeEntryValues($ct, $valuesToValidate, $siteId);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
			}
			foreach ($cleanValues as $fieldName => $fieldValue) {
				if (null === $fieldValue) {
					$entry->getProperties()->remove($fieldName);
				} else {
					$entry->setProperty($fieldName, $fieldValue);
				}
			}
		}

		$entityManager->persist($entry);
		$entityManager->flush();

		return $this->json($this->serialize($entry, $ct));
	}

	#[Route('/api/admin/content-entries/{typeSlug}/{id}/publish', name: 'api_admin_content_entries_publish', requirements: ['typeSlug' => '[a-z][a-z0-9_]{1,60}', 'id' => '\d+'], methods: ['POST'])]
	public function publishEntry(
		string $typeSlug,
		int $id,
		ContentTypeDefinitionRepository $contentTypes,
		CustomContentEntryRepository $entries,
		PermissionChecker $permissionChecker,
		ContentPublishingManager $publishingManager,
	): JsonResponse {
		$user = $this->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $contentTypes->findBySlugForSite($typeSlug, $siteId);
		if (!$ct instanceof ContentTypeDefinition || !$ct->isPublishableType()) {
			return $this->json(['error' => 'This content type does not support publishing.'], Response::HTTP_BAD_REQUEST);
		}
		$entry = $entries->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId || $entry->getContentTypeSlug() !== $typeSlug) {
			return $this->json(['error' => 'Entry not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'CustomContentEntry', 'publish', $entry)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$outcome = $publishingManager->requestPublish('customcontententry', $id, $user);

		return $this->json($outcome, $outcome['ok'] ? Response::HTTP_OK : Response::HTTP_CONFLICT);
	}

	#[Route('/api/admin/content-entries/{typeSlug}/{id}', name: 'api_admin_content_entries_delete', requirements: ['typeSlug' => '[a-z][a-z0-9_]{1,60}', 'id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function deleteEntry(
		string $typeSlug,
		int $id,
		Request $request,
		CustomContentEntryRepository $entries,
		PermissionChecker $permissionChecker,
		EntityManagerInterface $entityManager,
		?ImpactGuardService $impactGuard = null,
	): JsonResponse {
		$user = $this->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$entry = $entries->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId || $entry->getContentTypeSlug() !== $typeSlug) {
			return $this->json(['error' => 'Entry not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'CustomContentEntry', 'delete', $entry)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		if (null !== $impactGuard) {
			$force = $request->query->getBoolean('force');
			try {
				$impactGuard->assertCanProceed('custom_content_entry', (string) $id, 'delete', $siteId, $force, $user);
			} catch (EntityImpactConflictException $e) {
				return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
			}
		}

		$entityManager->remove($entry);
		$entityManager->flush();

		return $this->json(['ok' => true, 'deleted' => $id]);
	}

	/** @return array<string, mixed> */
	private function serialize(CustomContentEntry $entry, ContentTypeDefinition $ct): array
	{
		$values = [];
		foreach ($ct->getFieldSchema() as $field) {
			$name = (string) ($field['name'] ?? '');
			if ('' !== $name) {
				$values[$name] = $entry->getProperties()->get($name)?->getValue();
			}
		}

		return [
			'id' => (int) $entry->getId(),
			'contentTypeSlug' => $entry->getContentTypeSlug(),
			'title' => $entry->getTitle(),
			'slug' => $entry->getSlug(),
			'path' => $entry->getPath(),
			'isPublished' => (bool) $entry->isPublished(),
			'publishState' => $entry->getPublishState(),
			'values' => $values,
			'editorUrl' => null !== $entry->getPath() && '' !== $entry->getPath() ? '/'.ltrim($entry->getPath(), '/').'?edit' : null,
		];
	}

	private function slugify(string $title): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($title)));
		$slug = trim($slug, '-');

		return '' !== $slug ? substr($slug, 0, 120) : 'entry-'.substr(bin2hex(random_bytes(3)), 0, 6);
	}
}
