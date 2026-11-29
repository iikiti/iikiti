<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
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

		$list = $entries->findByContentTypeSlug($typeSlug, $siteId);

		return $this->json([
			'contentType' => [
				'slug' => $ct->getSlug(),
				'label' => $ct->getLabel(),
				'pluralLabel' => $ct->getPluralLabel(),
				'fields' => $ct->getFieldSchema(),
				'hasPublicRoutes' => $ct->hasPublicRoutes(),
				'routePrefix' => $ct->getRoutePrefix(),
			],
			'items' => array_map(fn (CustomContentEntry $e): array => $this->serialize($e, $ct), $list),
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

		$payload = json_decode((string) $request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}
		$title = trim((string) ($payload['title'] ?? ''));
		if ('' === $title) {
			return $this->json(['error' => 'Title is required.'], Response::HTTP_BAD_REQUEST);
		}
		$rawSlug = is_string($payload['slug'] ?? null) ? trim($payload['slug'], " \t\n\r\0\x0B/") : '';
		$slug = strtolower('' !== $rawSlug ? $rawSlug : $this->slugify($title));
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/', $slug)) {
			return $this->json(['error' => 'Invalid slug format.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$cleanValues = $validator->validateAndSanitizeEntryValues($ct, is_array($payload['values'] ?? null) ? $payload['values'] : []);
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
		foreach ($cleanValues as $fieldName => $fieldValue) {
			$entry->setProperty($fieldName, $fieldValue);
		}

		$path = null;
		if ($ct->hasPublicRoutes()) {
			$prefix = trim((string) ($ct->getRoutePrefix() ?? ''), '/');
			$path = '' !== $prefix ? $prefix.'/'.$slug : $slug;
			if ($reservedPrefixes->isReserved($path)) {
				return $this->json(['error' => sprintf('Route path "%s" uses a reserved prefix.', $path)], Response::HTTP_BAD_REQUEST);
			}
			$entry->setPath($path);
		}

		if (null !== $path) {
			if (strlen($path) > 512) {
				return $this->json(['error' => 'Route path exceeds 512 characters.'], Response::HTTP_BAD_REQUEST);
			}
			$pageCollision = $entityManager->getConnection()->fetchOne(
				$tableNames->qualifySql('SELECT 1 FROM page_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
				['siteId' => $siteId, 'path' => $path],
			);
			if (false !== $pageCollision) {
				return $this->json(['error' => sprintf('Route path "%s" conflicts with an existing page.', $path)], Response::HTTP_CONFLICT);
			}
		}

		try {
			$entityManager->getConnection()->transactional(static function () use ($entityManager, $tableNames, $entry, $path, $siteId): void {
				$entityManager->persist($entry);
				$entityManager->flush();
				if (null !== $path) {
					$entityManager->getConnection()->executeStatement(
						$tableNames->qualifySql('INSERT INTO custom_content_route_paths (site_id, entry_id, path) VALUES (:siteId, :entryId, :path)'),
						['siteId' => $siteId, 'entryId' => (int) $entry->getId(), 'path' => $path],
					);
				}
			});
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => sprintf('Route path "%s" is already in use.', (string) $path)], Response::HTTP_CONFLICT);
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

		$payload = json_decode((string) $request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}
		if (is_string($payload['title'] ?? null) && '' !== trim($payload['title'])) {
			$entry->setTitle(trim($payload['title']));
		}
		if (is_array($payload['values'] ?? null)) {
			try {
				$cleanValues = $validator->validateAndSanitizeEntryValues($ct, $payload['values']);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
			}
			foreach ($cleanValues as $fieldName => $fieldValue) {
				$entry->setProperty($fieldName, $fieldValue);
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
		CustomContentEntryRepository $entries,
		PermissionChecker $permissionChecker,
		EntityManagerInterface $entityManager,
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
			'editorUrl' => $entry->getPath() ? '/'.ltrim($entry->getPath(), '/').'?edit' : null,
		];
	}

	private function slugify(string $title): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($title)));
		$slug = trim($slug, '-');

		return '' !== $slug ? substr($slug, 0, 120) : 'entry-'.substr(bin2hex(random_bytes(3)), 0, 6);
	}
}
