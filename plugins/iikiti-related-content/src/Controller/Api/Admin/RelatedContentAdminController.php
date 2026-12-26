<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Controller\Api\Admin;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\RelatedContentBundle;
use iikiti\Extension\RelatedContent\Service\CuratedLinksService;
use iikiti\Extension\RelatedContent\Service\RelatedContentService;
use iikiti\Extension\RelatedContent\Service\RelatedPresenterRegistry;
use iikiti\Extension\RelatedContent\Service\RelatedSuggestionsService;
use iikiti\Extension\RelatedContent\Service\TermComplementRulesService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/related-content')]
#[IsGranted('ROLE_ADMIN')]
final class RelatedContentAdminController extends AbstractController
{
	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly IntranetPrincipalResolver $principalResolver,
		private readonly CuratedLinksService $curatedLinksService,
		private readonly RelatedContentService $relatedContentService,
		private readonly RelatedSuggestionsService $suggestionsService,
		private readonly TermComplementRulesService $termRulesService,
		private readonly RelatedPresenterRegistry $presenterRegistry,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	#[Route('/objects/{id}/links', name: 'api_admin_related_content_get_links', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function getLinks(int $id): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}
		$data = $this->curatedLinksService->getLinksForObject((int) $site->getId(), $id);

		return $this->privateJson($data, Response::HTTP_OK, ['ETag' => '"'.$data['etag'].'"']);
	}

	#[Route('/objects/{id}/links', name: 'api_admin_related_content_put_links', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function putLinks(int $id, Request $request): JsonResponse
	{
		[$site, $error, $actor] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->privateJson(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
		}

		$kind = is_string($payload['kind'] ?? null) ? strtolower(trim($payload['kind'])) : '';
		$rawTargets = $payload['targetIds'] ?? null;
		if (!in_array($kind, CuratedLinksService::VALID_STORAGE_KINDS, true) || !is_array($rawTargets)) {
			return $this->privateJson(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
		}

		$targetIds = [];
		foreach ($rawTargets as $tid) {
			if (is_numeric($tid) && (int) $tid > 0) {
				$targetIds[] = (int) $tid;
			}
		}

		try {
			$updated = $this->curatedLinksService->replaceLinks(
				siteId: (int) $site->getId(),
				sourceObjectId: $id,
				storageKind: $kind,
				targetIds: $targetIds,
				expectedEtag: $request->headers->get('If-Match'),
				actor: $actor,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => 'validation_failed', 'message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\RuntimeException $e) {
			return $this->privateJson(['error' => 'conflict', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->privateJson($updated, Response::HTTP_OK, ['ETag' => '"'.$updated['etag'].'"']);
	}

	#[Route('/objects/{id}/preview', name: 'api_admin_related_content_preview', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function preview(int $id, Request $request): JsonResponse
	{
		[$site, $error, $actor] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}
		$kind = RelationKind::tryFromInput($request->query->getString('kind', 'related')) ?? RelationKind::Related;
		$limit = max(1, min(RelatedContentService::MAX_LIMIT, $request->query->getInt('limit', 12)));

		$result = $this->relatedContentService->resolve(
			sourceObjectId: $id,
			kind: $kind,
			limit: $limit,
			viewer: $actor,
			site: $site,
			includeAttribution: true,
		);

		return $this->privateJson([
			'sourceObjectId' => $result->sourceObjectId,
			'kind' => $result->kind->value,
			'items' => array_map(static fn (RelatedItemView $v): array => $v->toPublicArray(), $result->items),
			'attribution' => $result->debugAttribution ?? [],
		]);
	}

	#[Route('/candidates', name: 'api_admin_related_content_candidates', methods: ['GET'])]
	public function searchCandidates(Request $request): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) $site->getId();
		$q = trim($request->query->getString('q', ''));
		$lookupTable = $this->tableNames->resolve('object_lookup');
		$propsTable = $this->tableNames->resolve('object_properties');
		$grantsTable = $this->tableNames->resolve('digital_asset_site_grants');

		$requestedTypes = $request->query->all('types');
		$allowedTypes = [] !== $requestedTypes ?
			$this->presenterRegistry->getSupportedTypes($requestedTypes) :
			$this->presenterRegistry->getSupportedTypes(RelatedContentService::DEFAULT_ALLOWED_TYPES);
		$allowedTypes = array_values(array_filter(
			$allowedTypes,
			static fn (string $t): bool => !in_array($t, SearchService::SENSITIVE_DENIED_TYPES, true),
		));
		if ([] === $allowedTypes) {
			return $this->privateJson(['items' => []]);
		}

		$nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		$pattern = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, lower(o.type) AS type, '.
				'COALESCE('.
				"  (SELECT CASE WHEN jsonb_typeof(p.value::jsonb) = 'string' THEN p.value::jsonb #>> '{}' ELSE NULL END ".
				"   FROM %s p WHERE p.object_id = o.id AND p.secret = FALSE AND p.name IN ('title', 'asset_title', 'page_title') LIMIT 1), ".
				"  o.asset_title, o.ecom_slug, o.evt_slug, '#' || o.id::text".
				') AS title '.
				'FROM %s o '.
				'WHERE lower(o.type) IN (:types) '.
				"AND (CASE WHEN lower(o.type) IN ('uploadeddigitalasset', 'externaldigitalasset') THEN ".
				'  EXISTS (SELECT 1 FROM %s g WHERE g.asset_id = o.id AND g.site_id = :site_id) '.
				"  AND o.asset_visibility = 'public' ".
				"  AND NOT (o.asset_expires_at IS NOT NULL AND o.asset_expires_at <= :asset_now AND o.asset_expiry_action = 'make_private') ".
				'ELSE o.site_id = :site_id END) '.
				'AND lower(COALESCE('.
				"  (SELECT CASE WHEN jsonb_typeof(p.value::jsonb) = 'string' THEN p.value::jsonb #>> '{}' ELSE NULL END ".
				"   FROM %s p WHERE p.object_id = o.id AND p.secret = FALSE AND p.name IN ('title', 'asset_title', 'page_title') LIMIT 1), ".
				"  o.asset_title, o.ecom_slug, o.evt_slug, '#' || o.id::text".
				')) LIKE :pattern '.
				'ORDER BY o.id DESC LIMIT 20',
				$propsTable,
				$lookupTable,
				$grantsTable,
				$propsTable,
			),
			[
				'types' => $allowedTypes,
				'site_id' => $siteId,
				'asset_now' => $nowUtc,
				'pattern' => $pattern,
			],
			[
				'types' => ArrayParameterType::STRING,
			],
		);

		return $this->privateJson(['items' => $rows]);
	}

	#[Route('/suggestions', name: 'api_admin_related_content_suggestions_list', methods: ['GET'])]
	public function listSuggestions(Request $request): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}
		$state = $request->query->getString('state', 'pending');
		$sourceId = $request->query->getInt('sourceObjectId', 0);

		return $this->privateJson([
			'items' => $this->suggestionsService->listSuggestions(
				(int) $site->getId(),
				'' !== $state ? $state : null,
				$sourceId > 0 ? $sourceId : null,
			),
		]);
	}

	#[Route('/suggestions/{id}/approve', name: 'api_admin_related_content_suggestions_approve', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function approveSuggestion(int $id): JsonResponse
	{
		[$site, $error, $actor] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}

		try {
			return $this->privateJson($this->suggestionsService->approve((int) $site->getId(), $id, $actor));
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => 'not_found', 'message' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\RuntimeException $e) {
			return $this->privateJson(['error' => 'conflict', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
		}
	}

	#[Route('/suggestions/{id}/dismiss', name: 'api_admin_related_content_suggestions_dismiss', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function dismissSuggestion(int $id): JsonResponse
	{
		[$site, $error, $actor] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}

		try {
			return $this->privateJson($this->suggestionsService->dismiss((int) $site->getId(), $id, $actor));
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => 'not_found', 'message' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}
	}

	#[Route('/term-rules', name: 'api_admin_related_content_term_rules_list', methods: ['GET'])]
	public function listTermRules(): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}

		return $this->privateJson(['items' => $this->termRulesService->listRules((int) $site->getId())]);
	}

	#[Route('/term-rules', name: 'api_admin_related_content_term_rules_save', methods: ['POST', 'PUT'])]
	public function saveTermRule(Request $request): JsonResponse
	{
		[$site, $error, $actor] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->privateJson(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$id = $this->termRulesService->saveRule(
				siteId: (int) $site->getId(),
				sourceTermId: (int) ($payload['sourceTermId'] ?? 0),
				targetTermId: (int) ($payload['targetTermId'] ?? 0),
				position: (int) ($payload['position'] ?? 0),
				maxItems: (int) ($payload['maxItems'] ?? 6),
				isEnabled: (bool) ($payload['isEnabled'] ?? true),
				actor: $actor,
			);

			return $this->privateJson(['id' => $id], Response::HTTP_OK);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => 'validation_failed', 'message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/term-rules/{id}', name: 'api_admin_related_content_term_rules_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function deleteTermRule(int $id): JsonResponse
	{
		[$site, $error, $actor] = $this->authorizeSite();
		if (null !== $error || null === $site) {
			return $error ?? $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}

		try {
			$this->termRulesService->deleteRule((int) $site->getId(), $id, $actor);

			return $this->privateJson(['deleted' => true]);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => 'not_found', 'message' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}
	}

	/**
	 * @return array{0: ?Site, 1: ?JsonResponse, 2: ?User}
	 */
	private function authorizeSite(): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site || null === $site->getId()) {
			return [null, $this->privateJson(['error' => 'site_not_found'], Response::HTTP_NOT_FOUND), null];
		}
		if (!$this->activationChecker->isActiveForSite(RelatedContentBundle::PLUGIN_SLUG, $site)) {
			return [null, $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND), null];
		}
		$actor = $this->principalResolver->resolveAuthenticatedUser();
		if (!$actor instanceof User || !$this->siteAccessPolicy->canManageSite($actor, $site)) {
			return [null, $this->privateJson(['error' => 'forbidden'], Response::HTTP_FORBIDDEN), null];
		}

		return [$site, null, $actor];
	}

	/**
	 * @param array<string, mixed>  $data
	 * @param array<string, string> $headers
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK, array $headers = []): JsonResponse
	{
		return new JsonResponse($data, $status, array_merge(['Cache-Control' => 'private, no-store'], $headers));
	}
}
