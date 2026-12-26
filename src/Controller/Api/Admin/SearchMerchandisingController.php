<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Entity\SearchMerchandisingTarget;
use iikiti\CMS\Search\Entity\SearchSynonym;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Enum\SearchMerchandisingMatchType;
use iikiti\CMS\Search\Enum\SearchMerchandisingTargetAction;
use iikiti\CMS\Search\Enum\SearchSynonymType;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingCache;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;
use iikiti\CMS\Search\Repository\SearchSynonymRepository;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Url\UriHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin REST API for managing per-site search synonyms, typo overrides,
 * query merchandising rules (pin/boost/demote/hide + scheduled banners),
 * and the anonymous public-visibility Preview & Explain simulator.
 */
#[AsController]
#[Route('/api/admin/search/merchandising')]
final class SearchMerchandisingController extends AbstractController
{
	public const int MAX_TARGETS_PER_RULE = 50;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SearchMerchandisingRuleRepository $ruleRepository,
		private readonly SearchSynonymRepository $synonymRepository,
		private readonly SearchIndexRepository $indexRepository,
		private readonly SearchMerchandisingCache $merchandisingCache,
		private readonly SearchService $searchService,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SiteRepository $siteRepository,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $appEnv = 'prod',
	) {
	}

	// -------------------------------------------------------------------------
	// Merchandising Rules CRUD
	// -------------------------------------------------------------------------

	#[Route('/rules', name: 'api_admin_search_merch_rules_list', methods: ['GET'])]
	public function listRules(Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		try {
			$siteId = $this->resolveReadableSiteId($request, $user, allowGlobal: false);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$qb = $this->ruleRepository->createQueryBuilder('r')
			->leftJoin('r.targets', 't')
			->addSelect('t')
			->where('r.siteId = :siteId')
			->setParameter('siteId', $siteId)
			->orderBy('r.priority', 'ASC')
			->addOrderBy('r.id', 'ASC');

		$indexSlug = $request->query->get('indexSlug');
		if (is_string($indexSlug) && '' !== trim($indexSlug)) {
			$qb->andWhere('LOWER(r.indexSlug) = :slug')->setParameter('slug', strtolower(trim($indexSlug)));
		}

		$enabled = $request->query->get('enabled');
		if (null !== $enabled && '' !== $enabled) {
			$bool = filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if (null !== $bool) {
				$qb->andWhere('r.enabled = :enabled')->setParameter('enabled', $bool);
			}
		}

		$q = $request->query->get('q');
		if (is_string($q) && '' !== trim($q)) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($q)));
			$qb->andWhere("(LOWER(r.name) LIKE :q ESCAPE '\\' OR LOWER(r.queryPattern) LIKE :q ESCAPE '\\')")
				->setParameter('q', '%'.$escaped.'%');
		}

		/** @var list<SearchMerchandisingRule> $rules */
		$rules = $qb->getQuery()->getResult();

		return $this->privateJson([
			'siteId' => $siteId,
			'items' => array_map($this->serializeRule(...), $rules),
			'total' => count($rules),
		]);
	}

	#[Route('/rules/{id<\d+>}', name: 'api_admin_search_merch_rules_get', methods: ['GET'])]
	public function getRule(int $id): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$rule = $this->ruleRepository->find($id);
		if (!$rule instanceof SearchMerchandisingRule) {
			return $this->privateJson(['error' => 'Merchandising rule not found.'], JsonResponse::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSite($user, $rule->getSiteId());

		return $this->privateJson($this->serializeRule($rule));
	}

	#[Route('/rules', name: 'api_admin_search_merch_rules_create', methods: ['POST'])]
	public function createRule(Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		try {
			$siteId = $this->resolveWritableSiteId($data, $user, allowGlobal: false);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}
		if ($siteId <= 0) {
			return $this->privateJson(['error' => 'A valid siteId (> 0) is required for merchandising rules.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$rule = $this->hydrateRule(new SearchMerchandisingRule($siteId, '', SearchMerchandisingMatchType::Exact), $data, $siteId);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->entityManager->persist($rule);
		$this->entityManager->flush();
		$this->merchandisingCache->invalidateRules();

		$ruleId = (int) ($rule->getId() ?? 0);
		$this->auditRecorder->record(
			summary: sprintf('Created search merchandising rule "%s"', $rule->getName()),
			action: 'search_merch_rule_created',
			objectType: 'search_merchandising_rule',
			objectId: $ruleId,
			afterState: $this->serializeRule($rule),
			siteId: $siteId,
		);
		$this->dispatchUpdatedTrigger($siteId, 'search_merchandising_rule', $ruleId, 'created', $rule->getIndexSlug());

		return $this->privateJson($this->serializeRule($rule), JsonResponse::HTTP_CREATED);
	}

	#[Route('/rules/{id<\d+>}', name: 'api_admin_search_merch_rules_update', methods: ['PUT'])]
	public function updateRule(int $id, Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$rule = $this->ruleRepository->find($id);
		if (!$rule instanceof SearchMerchandisingRule) {
			return $this->privateJson(['error' => 'Merchandising rule not found.'], JsonResponse::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSite($user, $rule->getSiteId());

		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		$before = $this->serializeRule($rule);
		try {
			$this->hydrateRule($rule, $data, $rule->getSiteId());
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->entityManager->flush();
		$this->merchandisingCache->invalidateRules();

		$this->auditRecorder->record(
			summary: sprintf('Updated search merchandising rule "%s"', $rule->getName()),
			action: 'search_merch_rule_updated',
			objectType: 'search_merchandising_rule',
			objectId: $id,
			beforeState: $before,
			afterState: $this->serializeRule($rule),
			siteId: $rule->getSiteId(),
		);
		$this->dispatchUpdatedTrigger($rule->getSiteId(), 'search_merchandising_rule', $id, 'updated', $rule->getIndexSlug());

		return $this->privateJson($this->serializeRule($rule));
	}

	#[Route('/rules/{id<\d+>}', name: 'api_admin_search_merch_rules_delete', methods: ['DELETE'])]
	public function deleteRule(int $id): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$rule = $this->ruleRepository->find($id);
		if (!$rule instanceof SearchMerchandisingRule) {
			return $this->privateJson(['error' => 'Merchandising rule not found.'], JsonResponse::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSite($user, $rule->getSiteId());

		$siteId = $rule->getSiteId();
		$name = $rule->getName();
		$indexSlug = $rule->getIndexSlug();
		$before = $this->serializeRule($rule);

		$this->entityManager->remove($rule);
		$this->entityManager->flush();
		$this->merchandisingCache->invalidateRules();

		$this->auditRecorder->record(
			summary: sprintf('Deleted search merchandising rule "%s"', $name),
			action: 'search_merch_rule_deleted',
			objectType: 'search_merchandising_rule',
			objectId: $id,
			beforeState: $before,
			siteId: $siteId,
		);
		$this->dispatchUpdatedTrigger($siteId, 'search_merchandising_rule', $id, 'deleted', $indexSlug);

		return $this->privateJson(['deleted' => true, 'id' => $id]);
	}

	// -------------------------------------------------------------------------
	// Synonyms & Typo Overrides CRUD
	// -------------------------------------------------------------------------

	#[Route('/synonyms', name: 'api_admin_search_synonyms_list', methods: ['GET'])]
	public function listSynonyms(Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		try {
			$siteId = $this->resolveReadableSiteId($request, $user, allowGlobal: true);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$qb = $this->synonymRepository->createQueryBuilder('s')
			->where('s.siteId IN (:siteIds)')
			->setParameter('siteIds', 0 === $siteId ? [0] : [0, $siteId])
			->orderBy('s.siteId', 'DESC')
			->addOrderBy('s.id', 'DESC');

		$type = $request->query->get('type');
		if (is_string($type) && '' !== trim($type)) {
			$enum = SearchSynonymType::tryFrom(trim($type));
			if (null !== $enum) {
				$qb->andWhere('s.type = :type')->setParameter('type', $enum->value);
			}
		}

		$indexSlug = $request->query->get('indexSlug');
		if (is_string($indexSlug) && '' !== trim($indexSlug)) {
			$qb->andWhere('LOWER(s.indexSlug) = :slug')->setParameter('slug', strtolower(trim($indexSlug)));
		}

		/** @var list<SearchSynonym> $synonyms */
		$synonyms = $qb->getQuery()->getResult();

		return $this->privateJson([
			'siteId' => $siteId,
			'isGlobalAdmin' => $this->siteAccessPolicy->isGlobalAdmin($user),
			'items' => array_map($this->serializeSynonym(...), $synonyms),
			'total' => count($synonyms),
		]);
	}

	#[Route('/synonyms', name: 'api_admin_search_synonyms_create', methods: ['POST'])]
	public function createSynonym(Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		try {
			$siteId = $this->resolveWritableSiteId($data, $user, allowGlobal: true);
			$synonym = $this->hydrateSynonym(new SearchSynonym($siteId, SearchSynonymType::Equivalent, []), $data, $siteId);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->entityManager->persist($synonym);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(
				['error' => 'A synonym or typo override with the same site, index, type, and source term already exists.'],
				JsonResponse::HTTP_CONFLICT,
			);
		}
		$this->merchandisingCache->invalidateSynonyms();

		$synId = (int) ($synonym->getId() ?? 0);
		$this->auditRecorder->record(
			summary: sprintf('Created search synonym (%s)', $synonym->getType()->value),
			action: 'search_synonym_created',
			objectType: 'search_synonym',
			objectId: $synId,
			afterState: $this->serializeSynonym($synonym),
			siteId: $siteId,
		);
		$this->dispatchUpdatedTrigger($siteId, 'search_synonym', $synId, 'created', $synonym->getIndexSlug());

		return $this->privateJson($this->serializeSynonym($synonym), JsonResponse::HTTP_CREATED);
	}

	#[Route('/synonyms/{id<\d+>}', name: 'api_admin_search_synonyms_update', methods: ['PUT'])]
	public function updateSynonym(int $id, Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$synonym = $this->synonymRepository->find($id);
		if (!$synonym instanceof SearchSynonym) {
			return $this->privateJson(['error' => 'Search synonym not found.'], JsonResponse::HTTP_NOT_FOUND);
		}
		if (0 === $synonym->getSiteId()) {
			if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw $this->createAccessDeniedException('Global admin privileges required to modify global synonyms.');
			}
		} else {
			$this->assertCanManageSite($user, $synonym->getSiteId());
		}

		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		$before = $this->serializeSynonym($synonym);
		try {
			$this->hydrateSynonym($synonym, $data, $synonym->getSiteId());
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(
				['error' => 'A synonym or typo override with the same site, index, type, and source term already exists.'],
				JsonResponse::HTTP_CONFLICT,
			);
		}
		$this->merchandisingCache->invalidateSynonyms();

		$this->auditRecorder->record(
			summary: sprintf('Updated search synonym #%d (%s)', $id, $synonym->getType()->value),
			action: 'search_synonym_updated',
			objectType: 'search_synonym',
			objectId: $id,
			beforeState: $before,
			afterState: $this->serializeSynonym($synonym),
			siteId: $synonym->getSiteId(),
		);
		$this->dispatchUpdatedTrigger($synonym->getSiteId(), 'search_synonym', $id, 'updated', $synonym->getIndexSlug());

		return $this->privateJson($this->serializeSynonym($synonym));
	}

	#[Route('/synonyms/{id<\d+>}', name: 'api_admin_search_synonyms_delete', methods: ['DELETE'])]
	public function deleteSynonym(int $id): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		$synonym = $this->synonymRepository->find($id);
		if (!$synonym instanceof SearchSynonym) {
			return $this->privateJson(['error' => 'Search synonym not found.'], JsonResponse::HTTP_NOT_FOUND);
		}
		if (0 === $synonym->getSiteId()) {
			if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw $this->createAccessDeniedException('Global admin privileges required to delete global synonyms.');
			}
		} else {
			$this->assertCanManageSite($user, $synonym->getSiteId());
		}

		$siteId = $synonym->getSiteId();
		$indexSlug = $synonym->getIndexSlug();
		$before = $this->serializeSynonym($synonym);

		$this->entityManager->remove($synonym);
		$this->entityManager->flush();
		$this->merchandisingCache->invalidateSynonyms();

		$this->auditRecorder->record(
			summary: sprintf('Deleted search synonym #%d', $id),
			action: 'search_synonym_deleted',
			objectType: 'search_synonym',
			objectId: $id,
			beforeState: $before,
			siteId: $siteId,
		);
		$this->dispatchUpdatedTrigger($siteId, 'search_synonym', $id, 'deleted', $indexSlug);

		return $this->privateJson(['deleted' => true, 'id' => $id]);
	}

	// -------------------------------------------------------------------------
	// Anonymous Public-Visibility Preview & Explain Simulator
	// -------------------------------------------------------------------------

	#[Route('/preview', name: 'api_admin_search_merch_preview', methods: ['GET'])]
	public function preview(Request $request): JsonResponse
	{
		$user = $this->requireAdminOrEditor();
		try {
			$siteId = $this->resolveReadableSiteId($request, $user, allowGlobal: false);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$rawQuery = $request->query->get('q');
		$query = trim($rawQuery ?? '');
		if ('' === $query || mb_strlen($query) > 500) {
			return $this->privateJson(['error' => 'Query parameter "q" must be between 1 and 500 characters.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		$rawSlug = $request->query->get('slug', 'frontend');
		$slug = '' !== trim($rawSlug) ? strtolower(trim($rawSlug)) : 'frontend';
		if ('admin' === $slug || 1 !== preg_match('/^[a-z0-9_-]{1,128}$/', $slug)) {
			return $this->privateJson(['error' => 'Merchandising preview is only available for non-admin search indexes.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$resolvedIndex = $this->indexRepository->findBySlug($slug, $siteId);
		if (null !== $resolvedIndex && SearchIndexType::Admin === $resolvedIndex->getType()) {
			return $this->privateJson(['error' => 'Merchandising preview cannot target an admin search index.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$rawMode = $request->query->get('mode', SearchParams::MODE_HYBRID);
		$mode = in_array(strtolower(trim($rawMode)), SearchParams::ALLOWED_MODES, true)
			? strtolower(trim($rawMode))
			: SearchParams::MODE_HYBRID;

		$limit = max(1, min(50, (int) $request->query->get('limit', 20)));
		$offset = max(0, min(1000, (int) $request->query->get('offset', 0)));

		$previewAt = null;
		$rawPreviewAt = $request->query->get('previewAt');
		if (is_string($rawPreviewAt) && '' !== trim($rawPreviewAt)) {
			try {
				$previewAt = new \DateTimeImmutable(trim($rawPreviewAt), new \DateTimeZone('UTC'));
			} catch (\Throwable) {
				return $this->privateJson(['error' => 'Parameter "previewAt" must be a valid ISO-8601 timestamp.'], JsonResponse::HTTP_BAD_REQUEST);
			}
		}

		$site = $this->siteRepository->find($siteId);
		if (!$site instanceof Site) {
			return $this->privateJson(['error' => 'Site not found.'], JsonResponse::HTTP_NOT_FOUND);
		}

		SiteRegistry::pushSite($site);
		try {
			$result = $this->searchService->searchMerchandisingPreview(
				slug: $slug,
				query: $query,
				options: [
					'mode' => $mode,
					'limit' => $limit,
					'offset' => $offset,
					'highlight' => true,
				],
				previewAt: $previewAt,
			);
		} finally {
			SiteRegistry::popSite();
		}

		return $this->privateJson([
			'siteId' => $siteId,
			'slug' => $slug,
			'query' => $query,
			'rewrittenQuery' => $result->rewrittenQuery,
			'mode' => $result->mode,
			'degraded' => $result->degraded,
			'total' => $result->total,
			'limit' => $result->limit,
			'offset' => $result->offset,
			'elapsedMs' => round($result->elapsedMs, 2),
			'banners' => $result->banners,
			'merchandising' => $result->merchandisingDebug,
			'hits' => array_map(static function (SearchHit $hit): array {
				$data = $hit->data;
				$scores = $data['_scores'] ?? null;
				$merch = $data['_merchandising'] ?? null;
				unset($data['_scores'], $data['_merchandising']);

				return [
					'id' => $hit->id,
					'type' => $hit->type,
					'rank' => $hit->rank,
					'data' => $data,
					'highlights' => $hit->highlights,
					'pinned' => is_array($merch) && true === ($merch['pinned'] ?? false),
					'merchandising' => is_array($merch) ? $merch : null,
					'scores' => is_array($scores) ? $scores : null,
				];
			}, $result->hits),
		]);
	}

	// -------------------------------------------------------------------------
	// Validation, Hydration & Serialization Helpers
	// -------------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $data
	 */
	private function hydrateRule(SearchMerchandisingRule $rule, array $data, int $siteId): SearchMerchandisingRule
	{
		$name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
		if ('' === $name || mb_strlen($name) > 255) {
			throw new \InvalidArgumentException('Rule name is required and must not exceed 255 characters.');
		}

		$indexSlug = $this->validateIndexSlug($data['indexSlug'] ?? null);
		$matchTypeRaw = is_string($data['matchType'] ?? null) ? trim($data['matchType']) : '';
		$matchType = SearchMerchandisingMatchType::tryFrom($matchTypeRaw);
		if (null === $matchType) {
			throw new \InvalidArgumentException('Invalid matchType.');
		}

		$pattern = is_string($data['queryPattern'] ?? null) ? trim($data['queryPattern']) : '';
		if (SearchMerchandisingMatchType::AllQueries === $matchType) {
			$pattern = '';
		} elseif ('' === $pattern) {
			throw new \InvalidArgumentException('queryPattern is required for the selected matchType.');
		} elseif (SearchMerchandisingMatchType::Regex === $matchType) {
			if (mb_strlen($pattern) > SearchMerchandisingRule::MAX_REGEX_LENGTH) {
				throw new \InvalidArgumentException(sprintf('Regex pattern must not exceed %d characters.', SearchMerchandisingRule::MAX_REGEX_LENGTH));
			}
			if (1 === preg_match('/\\\\[1-9]|\(\?(?:R|0|&|\+|-)/', $pattern)) {
				throw new \InvalidArgumentException('Regex pattern must not use backreferences or recursive subpatterns.');
			}
			$escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\//', '$1\/', $pattern);
			if (!is_string($escaped)) {
				throw new \InvalidArgumentException('Regex pattern is invalid.');
			}
			$delimited = '/'.$escaped.'/iu';
			$prevBacktrack = ini_get('pcre.backtrack_limit');
			$prevRecursion = ini_get('pcre.recursion_limit');
			ini_set('pcre.backtrack_limit', '10000');
			ini_set('pcre.recursion_limit', '100');
			try {
				$validEmpty = @preg_match($delimited, '');
				$validProbe = @preg_match($delimited, 'aaaaaaaaaaaaaaaaaaaa!');
				if (false === $validEmpty || false === $validProbe || PREG_NO_ERROR !== preg_last_error()) {
					throw new \InvalidArgumentException('Regex pattern is invalid or exceeds complexity limits.');
				}
			} finally {
				if (false !== $prevBacktrack) {
					ini_set('pcre.backtrack_limit', $prevBacktrack);
				}
				if (false !== $prevRecursion) {
					ini_set('pcre.recursion_limit', $prevRecursion);
				}
			}
		} elseif (mb_strlen($pattern) > SearchMerchandisingRule::MAX_PATTERN_LENGTH) {
			throw new \InvalidArgumentException(sprintf('queryPattern must not exceed %d characters.', SearchMerchandisingRule::MAX_PATTERN_LENGTH));
		}

		$startsAt = $this->parseOptionalUtcDate($data['startsAt'] ?? null, 'startsAt');
		$endsAt = $this->parseOptionalUtcDate($data['endsAt'] ?? null, 'endsAt');
		if (null !== $startsAt && null !== $endsAt && $endsAt <= $startsAt) {
			throw new \InvalidArgumentException('endsAt must be after startsAt.');
		}

		$bannerConfig = null;
		if (isset($data['bannerConfig']) && is_array($data['bannerConfig'])) {
			$bannerConfig = $this->validateBannerConfig($data['bannerConfig']);
		}

		$rule->setSiteId($siteId)
			->setName($name)
			->setDescription(is_string($data['description'] ?? null) ? trim($data['description']) : null)
			->setIndexSlug($indexSlug)
			->setMatchType($matchType)
			->setQueryPattern($pattern)
			->setPriority(max(0, min(10000, (int) ($data['priority'] ?? 100))))
			->setEnabled((bool) ($data['enabled'] ?? true))
			->setStartsAt($startsAt)
			->setEndsAt($endsAt)
			->setBannerConfig($bannerConfig);

		if (isset($data['targets']) && is_array($data['targets'])) {
			if (count($data['targets']) > self::MAX_TARGETS_PER_RULE) {
				throw new \InvalidArgumentException(sprintf('A merchandising rule may contain at most %d targets.', self::MAX_TARGETS_PER_RULE));
			}

			// Reconcile targets in-place by (objectType, objectId) so Doctrine never
			// executes INSERT before orphan-removal DELETE on uniq_search_merch_targets_rule_obj.
			$existingByKey = [];
			foreach ($rule->getTargets() as $existing) {
				$existingByKey[$existing->getObjectType().':'.$existing->getObjectId()] = $existing;
			}

			$seenKeys = [];
			$seenPinPositions = [];
			foreach ($data['targets'] as $targetData) {
				if (!is_array($targetData)) {
					continue;
				}
				$action = SearchMerchandisingTargetAction::tryFrom((string) ($targetData['action'] ?? ''));
				if (null === $action) {
					throw new \InvalidArgumentException('Invalid target action.');
				}
				$objectType = strtolower(trim((string) ($targetData['objectType'] ?? '')));
				$objectId = (int) ($targetData['objectId'] ?? 0);
				if (1 !== preg_match('/^[a-z0-9_]{1,64}$/', $objectType) || $objectId <= 0) {
					throw new \InvalidArgumentException('Target objectType must match [a-z0-9_]{1,64} and objectId must be positive.');
				}
				if (in_array($objectType, SearchService::SENSITIVE_DENIED_TYPES, true)) {
					throw new \InvalidArgumentException(sprintf('Object type "%s" cannot be used in merchandising rules.', $objectType));
				}

				$dedupeKey = $objectType.':'.$objectId;
				if (isset($seenKeys[$dedupeKey])) {
					throw new \InvalidArgumentException(sprintf('Duplicate target "%s" in the same rule.', $dedupeKey));
				}
				$seenKeys[$dedupeKey] = true;

				$position = null;
				$weight = null;
				if (SearchMerchandisingTargetAction::Pin === $action) {
					$position = isset($targetData['position']) ? (int) $targetData['position'] : 0;
					if ($position < SearchMerchandisingTarget::MIN_PIN_POSITION || $position > SearchMerchandisingTarget::MAX_PIN_POSITION) {
						throw new \InvalidArgumentException('Pin position must be between 1 and 50.');
					}
					if (isset($seenPinPositions[$position])) {
						throw new \InvalidArgumentException(sprintf('Duplicate pin position %d in the same rule.', $position));
					}
					$seenPinPositions[$position] = true;
				} elseif (SearchMerchandisingTargetAction::Boost === $action) {
					$weight = isset($targetData['weight']) ? (float) $targetData['weight'] : 1.5;
					if ($weight < SearchMerchandisingTarget::MIN_BOOST_WEIGHT || $weight > SearchMerchandisingTarget::MAX_BOOST_WEIGHT) {
						throw new \InvalidArgumentException('Boost weight must be between 1.1 and 10.0.');
					}
				} elseif (SearchMerchandisingTargetAction::Demote === $action) {
					$weight = isset($targetData['weight']) ? (float) $targetData['weight'] : 0.5;
					if ($weight < SearchMerchandisingTarget::MIN_DEMOTE_WEIGHT || $weight > SearchMerchandisingTarget::MAX_DEMOTE_WEIGHT) {
						throw new \InvalidArgumentException('Demote weight must be between 0.05 and 0.95.');
					}
				}

				if (isset($existingByKey[$dedupeKey])) {
					$existingByKey[$dedupeKey]
						->setAction($action)
						->setPosition($position)
						->setWeight($weight);
					unset($existingByKey[$dedupeKey]);
				} else {
					$rule->addTarget(new SearchMerchandisingTarget($rule, $action, $objectType, $objectId, $position, $weight));
				}
			}

			foreach ($existingByKey as $removed) {
				$rule->removeTarget($removed);
			}
		}

		return $rule;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function hydrateSynonym(SearchSynonym $synonym, array $data, int $siteId): SearchSynonym
	{
		$type = SearchSynonymType::tryFrom((string) ($data['type'] ?? ''));
		if (null === $type) {
			throw new \InvalidArgumentException('Invalid synonym type.');
		}

		$indexSlug = $this->validateIndexSlug($data['indexSlug'] ?? null);
		$termsRaw = is_array($data['terms'] ?? null) ? $data['terms'] : [];
		$terms = [];
		foreach ($termsRaw as $term) {
			if (!is_string($term)) {
				continue;
			}
			$norm = $this->normalizeTerm($term);
			if ('' === $norm) {
				continue;
			}
			if (mb_strlen($norm) > SearchSynonym::MAX_TERM_LENGTH) {
				throw new \InvalidArgumentException(sprintf('Each term must not exceed %d characters.', SearchSynonym::MAX_TERM_LENGTH));
			}
			$terms[] = $norm;
		}
		$terms = array_values(array_unique($terms));
		if (count($terms) > SearchSynonym::MAX_TERMS) {
			throw new \InvalidArgumentException(sprintf('A synonym entry may contain at most %d terms.', SearchSynonym::MAX_TERMS));
		}

		$sourceTerm = null;
		if (SearchSynonymType::Equivalent === $type) {
			if (count($terms) < 2) {
				throw new \InvalidArgumentException('Equivalent synonyms require at least 2 distinct terms.');
			}
		} else {
			$rawSource = is_string($data['sourceTerm'] ?? null) ? $this->normalizeTerm($data['sourceTerm']) : '';
			if ('' === $rawSource || mb_strlen($rawSource) > SearchSynonym::MAX_SOURCE_TERM_LENGTH) {
				throw new \InvalidArgumentException('sourceTerm is required for one_way and typo_override entries.');
			}
			$sourceTerm = $rawSource;

			if (SearchSynonymType::OneWay === $type && count($terms) < 1) {
				throw new \InvalidArgumentException('One-way synonyms require at least 1 target term.');
			}
			if (SearchSynonymType::TypoOverride === $type && 1 !== count($terms)) {
				throw new \InvalidArgumentException('Typo overrides require exactly 1 canonical replacement term.');
			}
		}

		return $synonym
			->setSiteId($siteId)
			->setIndexSlug($indexSlug)
			->setType($type)
			->setSourceTerm($sourceTerm)
			->setTerms($terms)
			->setEnabled((bool) ($data['enabled'] ?? true))
			->setNotes(is_string($data['notes'] ?? null) ? trim($data['notes']) : null);
	}

	/**
	 * @param array<string, mixed> $config
	 *
	 * @return array<string, mixed>
	 */
	private function validateBannerConfig(array $config): array
	{
		$title = is_string($config['title'] ?? null) ? trim(strip_tags($config['title'])) : '';
		if ('' === $title || mb_strlen($title) > 200) {
			throw new \InvalidArgumentException('Banner title is required and must not exceed 200 characters.');
		}

		$result = [
			'title' => $title,
			'placement' => in_array($config['placement'] ?? 'top', ['top', 'sidebar', 'inline'], true) ? $config['placement'] : 'top',
			'variant' => in_array($config['variant'] ?? 'promo', ['info', 'promo', 'accent', 'warning'], true) ? $config['variant'] : 'promo',
		];

		if (isset($config['body']) && is_string($config['body']) && '' !== trim($config['body'])) {
			$result['body'] = mb_substr(strip_tags(trim($config['body'])), 0, 1000);
		}
		if (isset($config['ctaLabel']) && is_string($config['ctaLabel']) && '' !== trim($config['ctaLabel'])) {
			$result['ctaLabel'] = mb_substr(strip_tags(trim($config['ctaLabel'])), 0, 80);
		}
		if (isset($config['ctaUrl']) && is_string($config['ctaUrl']) && '' !== trim($config['ctaUrl'])) {
			$rawUrl = trim($config['ctaUrl']);
			if (UriHelper::isSafeInternalPath($rawUrl)) {
				$result['ctaUrl'] = $rawUrl;
			} else {
				$allowedSchemes = 'prod' === $this->appEnv ? ['https'] : ['http', 'https'];
				$sanitized = UriHelper::sanitizeWebUrl($rawUrl, allowedSchemes: $allowedSchemes, allowRootRelative: false);
				if (null === $sanitized) {
					throw new \InvalidArgumentException('Banner ctaUrl must be a safe internal path (/...) or valid HTTPS URL.');
				}
				$result['ctaUrl'] = $sanitized;
			}
		}
		if (isset($config['imageAssetId']) && is_numeric($config['imageAssetId']) && (int) $config['imageAssetId'] > 0) {
			$result['imageAssetId'] = (int) $config['imageAssetId'];
		}

		return $result;
	}

	private function validateIndexSlug(mixed $raw): ?string
	{
		if (null === $raw || !is_string($raw) || '' === trim($raw)) {
			return null;
		}
		$slug = strtolower(trim($raw));
		if ('admin' === $slug) {
			throw new \InvalidArgumentException('Merchandising rules and synonyms cannot target the system "admin" index.');
		}
		if (1 !== preg_match('/^[a-z0-9_-]{1,128}$/', $slug)) {
			throw new \InvalidArgumentException('Invalid indexSlug.');
		}

		return $slug;
	}

	private function parseOptionalUtcDate(mixed $raw, string $field): ?\DateTimeImmutable
	{
		if (null === $raw || !is_string($raw) || '' === trim($raw)) {
			return null;
		}
		try {
			return new \DateTimeImmutable(trim($raw), new \DateTimeZone('UTC'));
		} catch (\Throwable) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid ISO-8601 date/time.', $field));
		}
	}

	private function normalizeTerm(string $term): string
	{
		$lower = mb_strtolower(trim($term));
		$collapsed = preg_replace('/\s+/u', ' ', $lower);

		return is_string($collapsed) ? $collapsed : $lower;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeRule(SearchMerchandisingRule $rule): array
	{
		$targets = [];
		foreach ($rule->getTargets() as $target) {
			$targets[] = [
				'id' => (int) ($target->getId() ?? 0),
				'action' => $target->getAction()->value,
				'objectType' => $target->getObjectType(),
				'objectId' => $target->getObjectId(),
				'position' => $target->getPosition(),
				'weight' => $target->getWeight(),
			];
		}

		return [
			'id' => (int) ($rule->getId() ?? 0),
			'siteId' => $rule->getSiteId(),
			'indexSlug' => $rule->getIndexSlug(),
			'name' => $rule->getName(),
			'description' => $rule->getDescription(),
			'enabled' => $rule->isEnabled(),
			'priority' => $rule->getPriority(),
			'matchType' => $rule->getMatchType()->value,
			'queryPattern' => $rule->getQueryPattern(),
			'startsAt' => $rule->getStartsAt()?->format('Y-m-d\TH:i:s\Z'),
			'endsAt' => $rule->getEndsAt()?->format('Y-m-d\TH:i:s\Z'),
			'bannerConfig' => $rule->getBannerConfig(),
			'targets' => $targets,
			'createdAt' => $rule->getCreatedAt()->format('Y-m-d\TH:i:s\Z'),
			'updatedAt' => $rule->getUpdatedAt()->format('Y-m-d\TH:i:s\Z'),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeSynonym(SearchSynonym $synonym): array
	{
		return [
			'id' => (int) ($synonym->getId() ?? 0),
			'siteId' => $synonym->getSiteId(),
			'indexSlug' => $synonym->getIndexSlug(),
			'type' => $synonym->getType()->value,
			'sourceTerm' => $synonym->getSourceTerm(),
			'terms' => $synonym->getTerms(),
			'enabled' => $synonym->isEnabled(),
			'notes' => $synonym->getNotes(),
			'createdAt' => $synonym->getCreatedAt()->format('Y-m-d\TH:i:s\Z'),
			'updatedAt' => $synonym->getUpdatedAt()->format('Y-m-d\TH:i:s\Z'),
		];
	}

	private function privateJson(mixed $data, int $status = JsonResponse::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, [
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Authorization, Cookie, X-AUTH-TOKEN',
		]);
	}

	private function requireAdminOrEditor(): User
	{
		if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_EDITOR')) {
			throw $this->createAccessDeniedException('Admin or editor privileges required.');
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			throw $this->createAccessDeniedException('Authentication required.');
		}

		return $user;
	}

	private function resolveReadableSiteId(Request $request, User $user, bool $allowGlobal): int
	{
		$raw = $request->query->get('siteId');
		if (null !== $raw && '' !== $raw) {
			$siteId = (int) $raw;
			if ($siteId < 0) {
				throw new \InvalidArgumentException('Parameter "siteId" must not be negative.');
			}
			if (0 === $siteId && $allowGlobal) {
				if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
					throw $this->createAccessDeniedException('Global admin privileges required to query global synonyms directly.');
				}

				return 0;
			}
			$this->assertCanManageSite($user, $siteId);

			return $siteId;
		}

		if (SiteRegistry::hasCurrent()) {
			$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
			if ($siteId > 0) {
				$this->assertCanManageSite($user, $siteId);

				return $siteId;
			}
		}

		$manageable = $this->siteAccessPolicy->getManageableSiteIds($user, ['ROLE_ADMIN', 'ROLE_SYSTEM', 'ROLE_EDITOR']);
		if ([] !== $manageable) {
			return (int) $manageable[0];
		}

		if ($allowGlobal && $this->siteAccessPolicy->isGlobalAdmin($user)) {
			return 0;
		}

		throw $this->createAccessDeniedException('No manageable site found.');
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function resolveWritableSiteId(array $data, User $user, bool $allowGlobal): int
	{
		$siteId = isset($data['siteId']) ? (int) $data['siteId'] : (SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0);
		if ($siteId < 0) {
			throw new \InvalidArgumentException('siteId must not be negative.');
		}
		if (0 === $siteId) {
			if (!$allowGlobal) {
				throw new \InvalidArgumentException('A valid siteId (> 0) is required.');
			}
			if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw $this->createAccessDeniedException('Global admin privileges required to create global synonyms.');
			}

			return 0;
		}

		$this->assertCanManageSite($user, $siteId);

		return $siteId;
	}

	private function assertCanManageSite(User $user, int $siteId): void
	{
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Invalid site scope.');
		}
		$site = $this->siteRepository->find($siteId);
		if (!$site instanceof Site) {
			throw new \InvalidArgumentException('Requested site does not exist.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return;
		}
		if (!$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_ADMIN', 'ROLE_SYSTEM', 'ROLE_EDITOR'])) {
			throw $this->createAccessDeniedException('Access denied for the requested site.');
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function decodeJson(Request $request): ?array
	{
		$content = $request->getContent();
		if ('' === trim($content)) {
			return null;
		}
		try {
			$decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);

			return is_array($decoded) ? $decoded : null;
		} catch (\JsonException) {
			return null;
		}
	}

	private function dispatchUpdatedTrigger(int $siteId, string $entityType, int $entityId, string $action, ?string $indexSlug): void
	{
		if (null === $this->pipelineDispatcher) {
			return;
		}
		$this->pipelineDispatcher->dispatch(
			siteId: $siteId,
			triggerKey: 'core.search.merchandising_updated',
			triggerPayload: [
				'record' => [
					'siteId' => $siteId,
					'entityType' => $entityType,
					'entityId' => $entityId,
					'action' => $action,
					'indexSlug' => $indexSlug,
				],
			],
		);
	}
}
