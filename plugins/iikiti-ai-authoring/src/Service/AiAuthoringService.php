<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Compliance\BrandVoiceGuardrailProviderInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\Diff\BlockTreeDiffer;
use iikiti\CMS\Content\Revision\RevisionManager;
use iikiti\CMS\Content\Revision\RevisionPreviewRenderer;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Workflow\LocaleAwareSaveWorkflowInterface;
use iikiti\CMS\Web\BlockEditor\Workflow\SaveWorkflowRegistry;
use iikiti\Extension\AiAuthoring\Exception\AiLayoutValidationException;
use iikiti\Extension\AiAuthoring\Pipeline\BlockTreeNormalizer;
use iikiti\Extension\AiAuthoring\Pipeline\BlockTreeValidationPipeline;
use iikiti\Extension\AiAuthoring\Prompt\BlockSchemaCatalogBuilder;
use iikiti\Extension\AiAuthoring\Prompt\LayoutPromptBuilder;
use iikiti\Extension\AiAuthoring\Prompt\ReusableBlockCatalogBuilder;
use iikiti\Extension\AiAuthoring\Prompt\ThemeTokenCatalogBuilder;
use iikiti\Extension\AiAuthoring\Provider\AiLayoutProviderRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Lock\LockFactory;

/**
 * API-first orchestration service for AI Prompt Page & Block Authoring.
 *
 * Strictly draft-only: this service has zero publish code paths and always
 * persists validated block trees via {@see SaveWorkflowRegistry} draft save.
 */
final readonly class AiAuthoringService
{
	private const PROPOSAL_TTL_SECONDS = 900;
	private const PROPOSAL_CACHE_PREFIX = 'iikiti.ai_authoring.proposal.';
	private const RATE_LIMIT_CACHE_PREFIX = 'iikiti.ai_authoring.rate.';
	private const MAX_PROMPT_CHARS = 4000;
	private const MAX_REFINEMENT_CHARS = 1500;

	public function __construct(
		private AiAuthoringConfigResolver $configResolver,
		private AiLayoutProviderRegistry $providers,
		private BlockSchemaCatalogBuilder $schemaCatalog,
		private ThemeTokenCatalogBuilder $themeTokens,
		private ReusableBlockCatalogBuilder $reusableCatalog,
		private LayoutPromptBuilder $promptBuilder,
		private BlockTreeNormalizer $normalizer,
		private BlockTreeValidationPipeline $validationPipeline,
		private BlockTypeRegistry $blockTypes,
		private RevisionTargetRegistry $targets,
		private RevisionManager $revisionManager,
		private BlockTreeDiffer $differ,
		private RevisionPreviewRenderer $previewRenderer,
		private SaveWorkflowRegistry $saveWorkflows,
		private CacheItemPoolInterface $cache,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?EditingModeResolver $editingModeResolver = null,
		private ?EditorLockManager $lockManager = null,
		private ?ContentPublishingManager $publishingManager = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?LockFactory $lockFactory = null,
		private ?BrandVoiceGuardrailProviderInterface $brandGuardrails = null,
	) {
	}

	public function generate(AiAuthoringGenerateRequest $req, User $actor): AiAuthoringGenerateResult
	{
		$config = $this->configResolver->resolve();
		if (!$config->enabled) {
			throw new ServiceUnavailableHttpException(null, 'AI authoring is currently disabled.');
		}

		$promptText = trim($req->prompt);
		if ('' === $promptText || mb_strlen($promptText, 'UTF-8') > self::MAX_PROMPT_CHARS) {
			throw new BadRequestHttpException(sprintf('Prompt must be between 1 and %d characters.', self::MAX_PROMPT_CHARS));
		}

		if (null !== $req->refinementNote && mb_strlen(trim($req->refinementNote), 'UTF-8') > self::MAX_REFINEMENT_CHARS) {
			throw new BadRequestHttpException(sprintf('Refinement note must not exceed %d characters.', self::MAX_REFINEMENT_CHARS));
		}

		if (1 !== preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $req->regionId)) {
			throw new BadRequestHttpException('Invalid regionId.');
		}

		if (!in_array($req->mode, [
			LayoutPromptBuilder::MODE_APPEND_REGION,
			LayoutPromptBuilder::MODE_REPLACE_REGION,
			LayoutPromptBuilder::MODE_REFACTOR_BLOCK,
		], true)) {
			throw new BadRequestHttpException('Invalid authoring mode.');
		}

		$this->enforceRateLimit($actor, $config->rateLimitPerMinute);

		$normalizedType = $this->normalizeContextType($req->contextType);
		$contentLocale = $this->normalizeLocale($req->contentLocale);
		[$target, $targetSiteId] = $this->loadAndAuthorizeTarget($normalizedType, $req->contextId, $actor, $contentLocale);

		$currentTree = $this->readDraftTree($target, $normalizedType, $contentLocale);
		$baseVersion = $this->readDraftVersion($target, $normalizedType);
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;

		$targetNode = null;
		$parentType = null;
		$parentAllowedChildTypes = null;
		$atRegionRoot = true;

		if (LayoutPromptBuilder::MODE_REFACTOR_BLOCK === $req->mode) {
			$targetBlockId = trim($req->targetBlockId ?? '');
			if ('' === $targetBlockId) {
				throw new BadRequestHttpException('targetBlockId is required for refactor_block mode.');
			}
			$located = $this->locateBlock($currentTree, $req->regionId, $targetBlockId);
			if (null === $located) {
				throw new NotFoundHttpException(sprintf('Target block "%s" not found in region "%s".', $targetBlockId, $req->regionId));
			}
			$targetNode = $located['node'];
			$parentType = $located['parentType'];
			$atRegionRoot = null === $parentType;
			if (null !== $parentType) {
				$parentAllowedChildTypes = $this->blockTypes->getAllowedChildTypes($parentType);
			}
		}

		$blockSchemas = $this->schemaCatalog->build($site, $normalizedType, $req->allowedRegionTypes);
		$tokens = $this->themeTokens->build();
		$reusableBlocks = $config->includeSyncedComponents ?
			$this->reusableCatalog->build($targetSiteId, $normalizedType, $req->contextId) :
			[];

		$pagePath = $target instanceof Page ? $target->getPagePath() : null;
		// Only apply guardrails when the active site matches the target object's site (prevents cross-site rule leakage for global admins).
		$guardrailSite = ($site instanceof \iikiti\CMS\Entity\Object\Site && (0 === $targetSiteId || (int) $site->getId() === $targetSiteId)) ?
			$site :
			null;
		$guardrailBlock = (null !== $guardrailSite && null !== $this->brandGuardrails) ?
			$this->brandGuardrails->getPromptGuardrails($guardrailSite, $contentLocale, $pagePath) :
			null;

		$layoutPrompt = $this->promptBuilder->build(
			mode: $req->mode,
			userPrompt: $promptText,
			regionId: $req->regionId,
			blockSchemas: $blockSchemas,
			themeTokens: $tokens,
			reusableBlocks: $reusableBlocks,
			config: $config,
			targetNode: $targetNode,
			parentType: $parentType,
			parentAllowedChildTypes: $parentAllowedChildTypes,
			refinementNote: $req->refinementNote,
			brandVoiceGuardrails: $guardrailBlock,
		);

		$provider = $this->providers->get($config->provider);
		$maxAttempts = 1 + $config->maxRepairAttempts;
		$lastException = null;
		$candidateTree = null;
		$normalizedSummary = '';
		$warnings = [];
		$usage = [];

		for ($attempt = 0; $attempt < $maxAttempts; ++$attempt) {
			$providerResponse = $provider->generateLayoutJson($layoutPrompt, $config);
			$usage = $providerResponse->usage;

			try {
				$normalized = $this->normalizer->normalize(
					$providerResponse->decoded,
					$site,
					$config,
					atRegionRoot: $atRegionRoot,
					parentAllowedChildTypes: $parentAllowedChildTypes,
					originalSubtree: $targetNode,
				);
				$splicedTree = $this->spliceIntoTree($currentTree, $req->regionId, $req->mode, $normalized->nodes, $req->targetBlockId);
				$candidateTree = $this->validationPipeline->validateAndSanitize($splicedTree, $normalizedType, $req->contextId, $targetSiteId);
				$normalizedSummary = $normalized->summary;
				$warnings = $normalized->warnings;
				$lastException = null;
				break;
			} catch (AiLayoutValidationException $e) {
				$lastException = $e;
				if ($attempt + 1 < $maxAttempts) {
					$feedback = sprintf(
						"Your previous JSON failed server validation: %s\nViolations: %s\nFix these exact issues and return ONLY the corrected JSON object.",
						$e->getMessage(),
						json_encode($e->violations, JSON_THROW_ON_ERROR),
					);
					$layoutPrompt = $layoutPrompt->withRepairAttempt($providerResponse->rawJson, $feedback);
				}
			}
		}

		if (null !== $lastException || null === $candidateTree) {
			throw $lastException ?? new AiLayoutValidationException('AI authoring failed to produce a valid block tree.');
		}

		$currentSnapshot = new RevisionSnapshot($currentTree, []);
		$candidateSnapshot = new RevisionSnapshot($candidateTree, []);
		$diff = $this->differ->diff($currentSnapshot, $candidateSnapshot)->toArray();
		$previewHtml = $this->previewRenderer->render($candidateSnapshot, $normalizedType, $target);

		$proposalId = bin2hex(random_bytes(16));
		$candidateHash = hash('sha256', json_encode($candidateTree, JSON_THROW_ON_ERROR));
		$proposalItem = $this->cache->getItem(self::PROPOSAL_CACHE_PREFIX.$proposalId);
		$proposalItem->set([
			'userId' => (int) ($actor->getId() ?? 0),
			'siteId' => $targetSiteId,
			'contextType' => $normalizedType,
			'contextId' => $req->contextId,
			'contentLocale' => $contentLocale,
			'baseVersion' => $baseVersion,
			'candidateTree' => $candidateTree,
			'candidateTreeHash' => $candidateHash,
			'promptSummary' => mb_substr($promptText, 0, 120, 'UTF-8'),
		]);
		$proposalItem->expiresAfter(self::PROPOSAL_TTL_SECONDS);
		$this->cache->save($proposalItem);

		$this->auditRecorder?->record(
			summary: sprintf('Generated AI layout proposal for %s #%d (%s)', $normalizedType, $req->contextId, $req->mode),
			action: 'ai_authoring_generated',
			objectType: $normalizedType,
			objectId: $req->contextId,
			details: ['provider' => $config->provider, 'model' => $config->model, 'mode' => $req->mode, 'region' => $req->regionId],
		);

		$complianceFindings = (null !== $guardrailSite && null !== $this->brandGuardrails) ?
			$this->brandGuardrails->lintCandidateTree($candidateTree, $guardrailSite, $contentLocale, $pagePath) :
			[];

		return new AiAuthoringGenerateResult(
			proposalId: $proposalId,
			summary: '' !== $normalizedSummary ? $normalizedSummary : 'Generated AI layout draft.',
			candidateTree: $candidateTree,
			diff: $diff,
			previewHtml: $previewHtml,
			warnings: $warnings,
			baseVersion: $baseVersion,
			usage: $usage,
			complianceFindings: $complianceFindings,
		);
	}

	public function apply(AiAuthoringApplyRequest $req, User $actor): AiAuthoringApplyResult
	{
		$config = $this->configResolver->resolve();
		if (!$config->enabled) {
			throw new ServiceUnavailableHttpException(null, 'AI authoring is currently disabled.');
		}

		$proposalId = trim($req->proposalId);
		if ('' === $proposalId || 1 !== preg_match('/^[a-f0-9]{32}$/', $proposalId)) {
			throw new NotFoundHttpException('AI authoring proposal not found or expired.');
		}

		$cacheKey = self::PROPOSAL_CACHE_PREFIX.$proposalId;
		$proposalLock = $this->lockFactory?->createLock('ai_authoring_proposal_'.$proposalId, 30.0);
		if (null !== $proposalLock && !$proposalLock->acquire()) {
			throw new ConflictHttpException('AI authoring proposal is already being applied.');
		}

		try {
			$item = $this->cache->getItem($cacheKey);
			if (!$item->isHit()) {
				throw new NotFoundHttpException('AI authoring proposal not found or expired.');
			}

			$proposal = $item->get();
			if (!is_array($proposal)) {
				$this->cache->deleteItem($cacheKey);
				throw new NotFoundHttpException('AI authoring proposal not found or expired.');
			}

			$normalizedType = $this->normalizeContextType($req->contextType);
			$contentLocale = $this->normalizeLocale($req->contentLocale);
			[$target, $targetSiteId] = $this->loadAndAuthorizeTarget($normalizedType, $req->contextId, $actor, $contentLocale);

			// Strict binding verification to prevent cross-user, cross-site, or cross-target replay.
			$actorId = (int) ($actor->getId() ?? 0);
			if (
				(int) ($proposal['userId'] ?? -1) !== $actorId ||
				(int) ($proposal['siteId'] ?? -1) !== $targetSiteId ||
				(string) ($proposal['contextType'] ?? '') !== $normalizedType ||
				(int) ($proposal['contextId'] ?? -1) !== $req->contextId ||
				($proposal['contentLocale'] ?? null) !== $contentLocale
			) {
				throw new AccessDeniedHttpException('AI authoring proposal does not match the current user or target.');
			}

			// Enforce Single-User Lock when active (matching EditorStateController).
			$this->enforceExclusiveLock($normalizedType, $req->contextId, $target, $actor, $contentLocale, $req->lockToken, $req->tabId);

			$currentVersion = $this->readDraftVersion($target, $normalizedType);
			$effectiveIfMatch = null !== $req->ifMatchVersion && '' !== trim($req->ifMatchVersion) ?
				trim($req->ifMatchVersion) :
				(string) ($proposal['baseVersion'] ?? '');
			if ((string) $currentVersion !== $effectiveIfMatch) {
				throw new ConflictHttpException('Draft has changed since this AI proposal was generated.');
			}

			/** @var array<string,list<array<string,mixed>>> $candidateTree */
			$candidateTree = is_array($proposal['candidateTree'] ?? null) ? $proposal['candidateTree'] : [];
			$expectedHash = (string) ($proposal['candidateTreeHash'] ?? '');
			$actualHash = hash('sha256', json_encode($candidateTree, JSON_THROW_ON_ERROR));
			if ('' === $expectedHash || !hash_equals($expectedHash, $actualHash)) {
				$this->cache->deleteItem($cacheKey);
				throw new NotFoundHttpException('AI authoring proposal integrity check failed.');
			}

			$sanitizedTree = $this->validationPipeline->validateAndSanitize($candidateTree, $normalizedType, $req->contextId, $targetSiteId);

			// Atomically consume single-use proposal before mutating persisted state.
			$this->cache->deleteItem($cacheKey);

			// Create automatic pre-apply checkpoint for non-localized targets.
			$checkpointNumber = null;
			if (null === $contentLocale) {
				$scopedSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : null;
				$note = sprintf('Before AI authoring: %s', (string) ($proposal['promptSummary'] ?? 'layout update'));
				$checkpoint = $this->revisionManager->createCheckpoint($normalizedType, $req->contextId, $actor, $note, $scopedSiteId > 0 ? $scopedSiteId : null);
				$revNum = is_array($checkpoint['revision'] ?? null) ? ($checkpoint['revision']['revisionNumber'] ?? null) : null;
				$checkpointNumber = is_numeric($revNum) ? (int) $revNum : null;
			}

			// Persist to DRAFT ONLY via SaveWorkflowRegistry — never publish().
			$workflow = $this->saveWorkflows->default();
			$saveResult = $workflow instanceof LocaleAwareSaveWorkflowInterface && null !== $contentLocale ?
				$workflow->saveForLocale($normalizedType, $req->contextId, $sanitizedTree, $effectiveIfMatch, $actor, $contentLocale) :
				$workflow->save($normalizedType, $req->contextId, $sanitizedTree, $effectiveIfMatch, $actor);

			if (true === $saveResult['conflict']) {
				throw new ConflictHttpException('Draft version conflict while applying AI proposal.');
			}
			if (true !== $saveResult['ok']) {
				throw new AiLayoutValidationException($saveResult['error'] ?? 'Failed to save AI draft.', $saveResult['violations'] ?? []);
			}

			$this->publishingManager?->onDraftSaved($normalizedType, $req->contextId, $actor);

			$newVersion = $saveResult['version'];

			$this->auditRecorder?->record(
				summary: sprintf('Applied AI layout draft to %s #%d (v%d)', $normalizedType, $req->contextId, $newVersion),
				action: 'ai_authoring_applied',
				objectType: $normalizedType,
				objectId: $req->contextId,
				details: ['version' => $newVersion, 'checkpointNumber' => $checkpointNumber, 'contentLocale' => $contentLocale],
			);

			return new AiAuthoringApplyResult(
				ok: true,
				version: $newVersion,
				checkpointNumber: $checkpointNumber,
				tree: $sanitizedTree,
			);
		} finally {
			$proposalLock?->release();
		}
	}

	private function normalizeContextType(string $contextType): string
	{
		$normalized = strtolower(trim($contextType));

		return 'page' === $normalized ? 'object' : $normalized;
	}

	private function normalizeLocale(?string $locale): ?string
	{
		if (null === $locale || '' === trim($locale)) {
			return null;
		}

		try {
			$parsed = LocaleTag::tryFromString($locale);
		} catch (\InvalidArgumentException) {
			$parsed = null;
		}
		if (null === $parsed) {
			throw new BadRequestHttpException(sprintf('Invalid content locale "%s".', $locale));
		}

		return $parsed->getTag();
	}

	/**
	 * @return array{0:DbObject, 1:int}
	 */
	private function loadAndAuthorizeTarget(string $normalizedType, int $contextId, User $actor, ?string $contentLocale): array
	{
		$provider = $this->targets->get($normalizedType);
		if (null === $provider) {
			throw new BadRequestHttpException(sprintf('Unsupported authoring target type "%s".', $normalizedType));
		}

		$target = $provider->load($contextId);
		if (!$target instanceof DbObject) {
			throw new NotFoundHttpException('Target content not found.');
		}

		if (!$provider->authorize($actor, $target, 'write')) {
			throw new AccessDeniedHttpException('You do not have permission to edit this content.');
		}

		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$isGlobalAdmin = null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($actor);
		if ($targetSiteId > 0 && !$isGlobalAdmin && ($currentSiteId <= 0 || $targetSiteId !== $currentSiteId)) {
			throw new AccessDeniedHttpException('Cross-site modification is forbidden.');
		}
		if (0 === $targetSiteId && !$isGlobalAdmin) {
			throw new AccessDeniedHttpException('Global objects can only be modified by a global administrator.');
		}

		if (null !== $contentLocale && !$target instanceof Page) {
			throw new BadRequestHttpException('Localized block editing is only supported on Page objects.');
		}

		return [$target, $targetSiteId];
	}

	private function enforceExclusiveLock(
		string $normalizedType,
		int $contextId,
		DbObject $target,
		User $actor,
		?string $contentLocale,
		?string $lockToken,
		?string $tabId,
	): void {
		if (null === $this->editingModeResolver || null === $this->lockManager) {
			return;
		}

		$resolution = $this->editingModeResolver->resolveForTarget($target);
		if (EditingMode::Exclusive !== $resolution->effectiveMode) {
			return;
		}

		$userId = (int) ($actor->getId() ?? 0);
		$lockKey = EditorLockKey::for(max(0, (int) $target->getSiteId()), $normalizedType, $contextId, $contentLocale);
		$validation = $this->lockManager->validateWriteAccess(
			$lockKey,
			$userId,
			trim($tabId ?? ''),
			trim($lockToken ?? ''),
		);
		if (!$validation->allowed) {
			throw new HttpException(423, 'Exclusive editing lock is held by another session or has expired.');
		}
	}

	private function enforceRateLimit(User $actor, int $limitPerMinute): void
	{
		$key = self::RATE_LIMIT_CACHE_PREFIX.(int) ($actor->getId() ?? 0);
		$item = $this->cache->getItem($key);
		$now = time();
		$timestamps = $item->isHit() && is_array($item->get()) ? $item->get() : [];
		$recent = array_values(array_filter($timestamps, static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) < 60));

		if (count($recent) >= $limitPerMinute) {
			throw new TooManyRequestsHttpException(60, sprintf('AI authoring rate limit of %d requests per minute exceeded.', $limitPerMinute));
		}

		$recent[] = $now;
		$item->set($recent);
		$item->expiresAfter(60);
		$this->cache->save($item);
	}

	/**
	 * @return array<string,list<array<string,mixed>>>
	 */
	private function readDraftTree(DbObject $target, string $normalizedType, ?string $contentLocale): array
	{
		if (null !== $contentLocale && $target instanceof Page) {
			$draftLocales = $target->getProperties()->get('dynamic_blocks_draft_locales')?->getValue();
			if (is_array($draftLocales) && is_array($draftLocales[$contentLocale] ?? null)) {
				/** @var array<string,list<array<string,mixed>>> $localized */
				$localized = $draftLocales[$contentLocale];

				return $localized;
			}
			$liveLocales = $target->getProperties()->get('dynamic_blocks_locales')?->getValue();
			if (is_array($liveLocales) && is_array($liveLocales[$contentLocale] ?? null)) {
				/** @var array<string,list<array<string,mixed>>> $localizedLive */
				$localizedLive = $liveLocales[$contentLocale];

				return $localizedLive;
			}
		}

		$keys = BlockContentKeys::forContext($normalizedType);
		$raw = $target->getProperties()->get($keys->draftKey)?->getValue() ??
			$target->getProperties()->get($keys->publishedKey)?->getValue() ??
			[];

		/** @var array<string,list<array<string,mixed>>> $tree */
		$tree = is_array($raw) ? $raw : [];

		return $tree;
	}

	private function readDraftVersion(DbObject $target, string $normalizedType): int
	{
		$keys = BlockContentKeys::forContext($normalizedType);
		$raw = $target->getProperties()->get($keys->versionKey)?->getValue();

		return is_numeric($raw) ? (int) $raw : 0;
	}

	/**
	 * @param array<string,list<array<string,mixed>>> $tree
	 *
	 * @return array{node:array<string,mixed>, parentType:?string}|null
	 */
	private function locateBlock(array $tree, string $regionId, string $blockId): ?array
	{
		if (!isset($tree[$regionId])) {
			return null;
		}

		return $this->searchNodes($tree[$regionId], $blockId, null);
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 *
	 * @return array{node:array<string,mixed>, parentType:?string}|null
	 */
	private function searchNodes(array $nodes, string $blockId, ?string $parentType): ?array
	{
		foreach ($nodes as $node) {
			if (($node['id'] ?? null) === $blockId) {
				return ['node' => $node, 'parentType' => $parentType];
			}
			if (is_array($node['children'] ?? null)) {
				/** @var list<array<string,mixed>> $children */
				$children = $node['children'];
				$found = $this->searchNodes($children, $blockId, is_string($node['type'] ?? null) ? $node['type'] : null);
				if (null !== $found) {
					return $found;
				}
			}
		}

		return null;
	}

	/**
	 * @param array<string,list<array<string,mixed>>> $currentTree
	 * @param list<array<string,mixed>>               $generatedNodes
	 *
	 * @return array<string,list<array<string,mixed>>>
	 */
	private function spliceIntoTree(
		array $currentTree,
		string $regionId,
		string $mode,
		array $generatedNodes,
		?string $targetBlockId,
	): array {
		$next = $currentTree;
		$existingRegion = $next[$regionId] ?? [];

		if (LayoutPromptBuilder::MODE_REPLACE_REGION === $mode) {
			$next[$regionId] = $generatedNodes;

			return $next;
		}

		if (LayoutPromptBuilder::MODE_APPEND_REGION === $mode) {
			$next[$regionId] = array_merge($existingRegion, $generatedNodes);

			return $next;
		}

		$next[$regionId] = $this->replaceNodeRecursive($existingRegion, (string) $targetBlockId, $generatedNodes);

		return $next;
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 * @param list<array<string,mixed>> $replacement
	 *
	 * @return list<array<string,mixed>>
	 */
	private function replaceNodeRecursive(array $nodes, string $targetId, array $replacement): array
	{
		$out = [];
		foreach ($nodes as $node) {
			if (($node['id'] ?? null) === $targetId) {
				foreach ($replacement as $rep) {
					$out[] = $rep;
				}
				continue;
			}
			if (is_array($node['children'] ?? null)) {
				/** @var list<array<string,mixed>> $children */
				$children = $node['children'];
				$node['children'] = $this->replaceNodeRecursive($children, $targetId, $replacement);
			}
			$out[] = $node;
		}

		return $out;
	}
}
