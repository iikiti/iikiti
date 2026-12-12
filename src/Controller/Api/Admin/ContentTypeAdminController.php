<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaEvolutionService;
use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaLockedException;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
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
class ContentTypeAdminController extends AppController
{
	#[Route('/api/admin/content-types', name: 'api_admin_content_types_list', methods: ['GET'])]
	public function list(ContentTypeDefinitionRepository $repo, PermissionChecker $permissionChecker): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'read')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		return $this->json([
			'items' => array_map(fn (ContentTypeDefinition $ct): array => $this->serialize($ct), $repo->findAvailableForSite($siteId)),
			'fieldTypes' => CustomContentEntryValidator::FIELD_TYPES,
		]);
	}

	#[Route('/api/admin/content-types', name: 'api_admin_content_types_create', methods: ['POST'])]
	public function create(
		Request $request,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		CustomContentEntryValidator $validator,
		ReservedRoutePrefixRegistry $reservedPrefixes,
		DatabaseTableNameResolver $tableNames,
		EntityManagerInterface $entityManager,
		ObjectPropertyDefinitionRegistry $registry,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}

		$scope = (string) ($payload['scope'] ?? 'site');
		$siteId = 'global' === $scope ? 0 : (SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0);
		if (0 === $siteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can create global content types.'], Response::HTTP_FORBIDDEN);
		}

		$slug = strtolower(trim((string) ($payload['slug'] ?? '')));
		if (1 !== preg_match('/^[a-z][a-z0-9_]{1,60}$/', $slug)) {
			return $this->json(['error' => 'Content type slug must match /^[a-z][a-z0-9_]{1,60}$/.'], Response::HTTP_BAD_REQUEST);
		}
		$label = trim((string) ($payload['label'] ?? ''));
		if ('' === $label || mb_strlen($label) > 128) {
			return $this->json(['error' => 'Label is required (max 128 chars).'], Response::HTTP_BAD_REQUEST);
		}
		$hasPublicRoutes = (bool) ($payload['hasPublicRoutes'] ?? true);
		$rawPrefix = is_string($payload['routePrefix'] ?? null) ? trim($payload['routePrefix'], " \t\n\r\0\x0B/") : '';
		$routePrefix = strtolower('' !== $rawPrefix ? $rawPrefix : str_replace('_', '-', $slug));
		if ($hasPublicRoutes) {
			if (strlen($routePrefix) > 128 || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,63}(?:\/[a-z0-9][a-z0-9_-]{0,63}){0,3}$/', $routePrefix)) {
				return $this->json(['error' => 'Invalid routePrefix format (max 128 chars).'], Response::HTTP_BAD_REQUEST);
			}
			if ($reservedPrefixes->isReserved($routePrefix)) {
				return $this->json(['error' => sprintf('Route prefix "%s" is reserved.', $routePrefix)], Response::HTTP_BAD_REQUEST);
			}
		}

		$pluralLabel = trim((string) ($payload['pluralLabel'] ?? $label.'s'));
		if ('' === $pluralLabel || mb_strlen($pluralLabel) > 128) {
			return $this->json(['error' => 'Plural label must be 1–128 characters.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$fields = $validator->validateAndNormalizeSchema(is_array($payload['fields'] ?? null) ? $payload['fields'] : []);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setSiteId($siteId);
		$ct->setCreatorId((int) ($user->getId() ?? 0));
		$ct->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$ct->setSlug($slug);
		$ct->setLabel($label);
		$ct->setPluralLabel($pluralLabel);
		$ct->setHasPublicRoutes($hasPublicRoutes);
		$ct->setRoutePrefix($hasPublicRoutes ? $routePrefix : null);
		$ct->setIsPublishableType((bool) ($payload['isPublishable'] ?? true));
		$ct->setSchemaVersion(1);
		$ct->setFieldSchema($fields);

		try {
			$entityManager->getConnection()->transactional(static function () use ($entityManager, $tableNames, $ct, $slug, $siteId): void {
				$entityManager->persist($ct);
				$entityManager->flush();
				$entityManager->getConnection()->executeStatement(
					$tableNames->qualifySql('INSERT INTO content_type_slug_registry (content_type_id, site_id, slug) VALUES (:ctId, :siteId, :slug)'),
					['ctId' => (int) $ct->getId(), 'siteId' => $siteId, 'slug' => $slug],
				);
			});
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => sprintf('Content type slug "%s" already exists.', $slug)], Response::HTTP_CONFLICT);
		}

		$registry->reset();

		return $this->json($this->serialize($ct), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/content-types/{id}', name: 'api_admin_content_types_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function update(
		int $id,
		Request $request,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		CustomContentEntryValidator $validator,
		EntityManagerInterface $entityManager,
		ObjectPropertyDefinitionRegistry $registry,
		ContentTypeSchemaEvolutionService $schemaEvolution,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'write', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $ct->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can modify global content types.'], Response::HTTP_FORBIDDEN);
		}

		$rawBody = $request->getContent();
		if (strlen($rawBody) > 262_144) {
			return $this->json(['error' => 'Payload exceeds 256 KiB limit.'], Response::HTTP_BAD_REQUEST);
		}
		$payload = json_decode($rawBody, true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
		}
		$nextLabel = null;
		if (is_string($payload['label'] ?? null) && '' !== trim($payload['label'])) {
			$nextLabel = trim($payload['label']);
			if (mb_strlen($nextLabel) > 128) {
				return $this->json(['error' => 'Label must be at most 128 characters.'], Response::HTTP_BAD_REQUEST);
			}
		}
		$nextPlural = null;
		if (is_string($payload['pluralLabel'] ?? null) && '' !== trim($payload['pluralLabel'])) {
			$nextPlural = trim($payload['pluralLabel']);
			if (mb_strlen($nextPlural) > 128) {
				return $this->json(['error' => 'Plural label must be at most 128 characters.'], Response::HTTP_BAD_REQUEST);
			}
		}

		if (is_array($payload['fields'] ?? null)) {
			$rawOperations = is_array($payload['operations'] ?? null) ? $payload['operations'] : [];
			try {
				$normalizedPreview = $validator->validateAndNormalizeSchema($payload['fields']);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
			}

			$schemaActuallyChanged = $normalizedPreview !== $ct->getFieldSchema() || [] !== $rawOperations;
			if ($schemaActuallyChanged && !is_numeric($payload['expectedSchemaVersion'] ?? null)) {
				return $this->json([
					'error' => 'expectedSchemaVersion is required when modifying field_schema.',
					'code' => 'schema_version_conflict',
					'currentSchemaVersion' => $ct->getSchemaVersion(),
				], Response::HTTP_CONFLICT);
			}

			if (ContentTypeSchemaEvolutionService::containsBypassGracePeriodOp($rawOperations)) {
				if (!$siteAccessPolicy->isGlobalAdmin($user)) {
					return $this->json(['error' => 'Only global administrators can bypass the deprecation grace period.'], Response::HTTP_FORBIDDEN);
				}
			}

			if (ContentTypeSchemaEvolutionService::containsDestructiveOp($rawOperations)) {
				if (!$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'delete', $ct)) {
					return $this->json(['error' => 'Destructive schema operations require delete permission.'], Response::HTTP_FORBIDDEN);
				}
				if (!$this->isGranted('IS_AUTHENTICATED_RECENTLY')) {
					return $this->json(['error' => 'Recent authentication required for destructive schema operations.'], Response::HTTP_FORBIDDEN);
				}
			}

			$expectedVersion = is_numeric($payload['expectedSchemaVersion'] ?? null) ?
				(int) $payload['expectedSchemaVersion'] :
				$ct->getSchemaVersion();
			$impactToken = is_string($payload['impactToken'] ?? null) ? $payload['impactToken'] : null;
			$rewriteReferences = is_string($payload['rewriteReferences'] ?? null) ? strtolower(trim($payload['rewriteReferences'])) : 'none';

			try {
				$result = $schemaEvolution->apply(
					ct: $ct,
					rawFields: $payload['fields'],
					rawOperations: $rawOperations,
					expectedSchemaVersion: $expectedVersion,
					impactToken: $impactToken,
					actorId: (int) ($user->getId() ?? 0),
					actorType: 'user',
					rewriteReferences: $rewriteReferences,
					actorUser: $user,
				);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
			} catch (\DomainException $e) {
				return $this->json(['error' => $e->getMessage(), 'code' => 'schema_version_conflict'], Response::HTTP_CONFLICT);
			} catch (ContentTypeSchemaLockedException $e) {
				return $this->json(['error' => $e->getMessage(), 'code' => 'schema_locked', 'activeRunId' => $e->activeRunId], Response::HTTP_LOCKED);
			}

			if ('confirmation_required' === $result['mode'] && isset($result['report'])) {
				return $this->json([
					'error' => 'Schema change requires impact confirmation.',
					'code' => 'schema_impact_confirmation_required',
					'report' => $result['report']->toArray(),
				], Response::HTTP_CONFLICT);
			}

			if ('batch' === $result['mode']) {
				if (null !== $nextLabel || null !== $nextPlural) {
					if (null !== $nextLabel) {
						$ct->setLabel($nextLabel);
					}
					if (null !== $nextPlural) {
						$ct->setPluralLabel($nextPlural);
					}
					$entityManager->flush();
				}

				return $this->json([
					'status' => 'queued',
					'runId' => $result['runId'] ?? null,
					'batchJobId' => $result['batchJobId'] ?? null,
				], Response::HTTP_ACCEPTED);
			}

			$reloaded = $this->loadReadable($repo, $id) ?? $ct;
			if (null !== $nextLabel || null !== $nextPlural) {
				if (null !== $nextLabel) {
					$reloaded->setLabel($nextLabel);
				}
				if (null !== $nextPlural) {
					$reloaded->setPluralLabel($nextPlural);
				}
				$entityManager->flush();
				$registry->reset();
			}
			$data = $this->serialize($reloaded);
			if (isset($result['run'])) {
				$data['migration'] = $result['run'];
			}

			return $this->json($data);
		}

		if (null !== $nextLabel) {
			$ct->setLabel($nextLabel);
		}
		if (null !== $nextPlural) {
			$ct->setPluralLabel($nextPlural);
		}
		$entityManager->flush();
		$registry->reset();

		return $this->json($this->serialize($ct));
	}

	#[Route('/api/admin/content-types/{id}', name: 'api_admin_content_types_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function delete(
		int $id,
		Request $request,
		ContentTypeDefinitionRepository $repo,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		DatabaseTableNameResolver $tableNames,
		EntityManagerInterface $entityManager,
		ObjectPropertyDefinitionRegistry $registry,
	): JsonResponse {
		$user = $this->getUser();
		$ct = $this->loadReadable($repo, $id);
		if (!$ct instanceof ContentTypeDefinition) {
			return $this->json(['error' => 'Content type not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$user instanceof User || !$permissionChecker->canAccess($user, 'ContentTypeDefinition', 'delete', $ct)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (0 === (int) $ct->getSiteId() && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete global content types.'], Response::HTTP_FORBIDDEN);
		}

		$ctSiteId = (int) $ct->getSiteId();
		$siteSql = $ctSiteId > 0 ? ' AND site_id = :siteId' : '';
		$countParams = ['slug' => $ct->getSlug()];
		if ($ctSiteId > 0) {
			$countParams['siteId'] = $ctSiteId;
		}
		$entryCount = (int) $entityManager->getConnection()->fetchOne(
			$tableNames->qualifySql('SELECT COUNT(*) FROM object_lookup WHERE type = \'customcontententry\' AND cce_content_type_slug = :slug'.$siteSql),
			$countParams,
		);
		if ($entryCount > 0 && !$request->query->getBoolean('force')) {
			return $this->json([
				'error' => sprintf('Content type has %d entry/entries. Pass ?force=1 to delete.', $entryCount),
				'entryCount' => $entryCount,
			], Response::HTTP_CONFLICT);
		}

		$entityManager->getConnection()->transactional(static function () use ($entityManager, $ct, $entryCount, $ctSiteId): void {
			if ($entryCount > 0) {
				$criteria = ['contentTypeSlug' => $ct->getSlug()];
				if ($ctSiteId > 0) {
					$criteria['site'] = $ctSiteId;
				}
				$repo = $entityManager->getRepository(\iikiti\CMS\Entity\Object\CustomContentEntry::class);
				while (true) {
					/** @psalm-suppress TooManyArguments */
					$batch = $repo->findBy($criteria, ['id' => 'ASC'], 100, 0, ['filterBySite' => false, 'filterByPublished' => false]);
					if ([] === $batch) {
						break;
					}
					foreach ($batch as $entry) {
						$entityManager->remove($entry);
					}
					$entityManager->flush();
				}
			}
			$entityManager->remove($ct);
			$entityManager->flush();
		});
		$registry->reset();

		return $this->json(['ok' => true, 'deleted' => $id]);
	}

	private function loadReadable(ContentTypeDefinitionRepository $repo, int $id): ?ContentTypeDefinition
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$ct = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$ct instanceof ContentTypeDefinition || (0 !== (int) $ct->getSiteId() && (int) $ct->getSiteId() !== $siteId)) {
			return null;
		}

		return $ct;
	}

	/** @return array<string, mixed> */
	private function serialize(ContentTypeDefinition $ct): array
	{
		return [
			'id' => (int) $ct->getId(),
			'slug' => $ct->getSlug(),
			'logicalType' => $ct->getLogicalObjectType(),
			'label' => $ct->getLabel(),
			'pluralLabel' => $ct->getPluralLabel(),
			'hasPublicRoutes' => $ct->hasPublicRoutes(),
			'routePrefix' => $ct->getRoutePrefix(),
			'isPublishable' => $ct->isPublishableType(),
			'schemaVersion' => $ct->getSchemaVersion(),
			'fields' => $ct->getFieldSchema(),
			'siteId' => (int) $ct->getSiteId(),
			'isGlobal' => 0 === (int) $ct->getSiteId(),
		];
	}
}
