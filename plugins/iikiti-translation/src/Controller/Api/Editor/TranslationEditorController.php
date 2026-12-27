<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Controller\Api\Editor;

use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\Extension\Translation\Service\AiDraftTranslationOrchestrator;
use iikiti\Extension\Translation\Service\GlossaryService;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use iikiti\Extension\Translation\Service\TranslationMemoryService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-translation')]
#[Route('/api/editor/translation')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class TranslationEditorController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly ContentAccessPolicy $contentAccessPolicy,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/{objectType}/{objectId}/side-by-side', name: 'api_editor_translation_side_by_side', requirements: ['objectId' => '\d+'], methods: ['GET'])]
	public function sideBySide(
		string $objectType,
		int $objectId,
		Request $request,
		TranslatableTargetRegistry $targetRegistry,
		TranslationDriftService $driftService,
		TranslationMemoryService $memoryService,
		GlossaryService $glossaryService,
		AiDraftTranslationOrchestrator $aiOrchestrator,
	): JsonResponse {
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->noStoreJson(['error' => 'MFA verification required.'], Response::HTTP_UNAUTHORIZED);
		}
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$user = $this->getUser();
		if (!$site instanceof Site || !$user instanceof User) {
			return $this->noStoreJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}
		$provider = $targetRegistry->get($objectType);
		$object = $provider?->loadObject((int) $site->getId(), $objectId);
		if (null === $provider || null === $object) {
			return $this->noStoreJson(['error' => 'Target object not found.'], Response::HTTP_NOT_FOUND);
		}

		$accessContext = 'customcontententry' === $objectType ? 'object' : $objectType;
		if (!$this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'read', $object)) {
			return $this->noStoreJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$sourceLocale = trim($request->query->getString('sourceLocale', $driftService->resolveSourceLocale($site, $object)));
		$targetLocale = trim($request->query->getString('targetLocale', ''));
		if ('' === $targetLocale) {
			$targets = $driftService->resolveTargetLocales($site, $sourceLocale);
			$targetLocale = $targets[0] ?? '';
		}

		$supported = array_map(static fn ($t): string => $t->getTag(), $site->getSupportedContentLocales() ?? []);
		if ('' === $targetLocale || $targetLocale === $sourceLocale) {
			return $this->noStoreJson([
				'objectType' => $objectType,
				'objectId' => $objectId,
				'sourceLocale' => $sourceLocale,
				'targetLocale' => $targetLocale,
				'supportedLocales' => $supported,
				'aiAvailable' => false,
				'canPublish' => false,
				'units' => [],
				'warning' => 'Configure at least one additional target content locale on this site.',
			]);
		}

		try {
			$units = $provider->extractUnits($object, $sourceLocale, $targetLocale, preferDraft: true);
			$glossaryTerms = $glossaryService->listTerms((int) $site->getId(), $sourceLocale, $targetLocale, includeGlobal: true);
			$serialized = [];
			foreach ($units as $unit) {
				$tmMatches = $memoryService->lookup($site, $sourceLocale, $targetLocale, $unit->sourceText, minSimilarity: 0.70, limit: 3);
				$matchedGlossary = GlossaryService::matchTermsInMemory($glossaryTerms, $unit->sourceText);
				$dntViolations = null !== $unit->targetText && '' !== trim($unit->targetText) ?
					$glossaryService->findDntViolations($matchedGlossary, $unit->targetText) :
					[];

				$row = $unit->toArray();
				$row['tmMatches'] = $tmMatches;
				$row['glossaryTerms'] = $matchedGlossary;
				$row['dntViolations'] = $dntViolations;
				$serialized[] = $row;
			}
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return $this->noStoreJson([
			'objectType' => $objectType,
			'objectId' => $objectId,
			'sourceLocale' => $sourceLocale,
			'targetLocale' => $targetLocale,
			'supportedLocales' => $supported,
			'aiAvailable' => $aiOrchestrator->isAvailable($site),
			'canPublish' => $this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'publish', $object),
			'units' => $serialized,
		]);
	}

	#[Route('/{objectType}/{objectId}/save', name: 'api_editor_translation_save', requirements: ['objectId' => '\d+'], methods: ['POST'])]
	public function save(
		string $objectType,
		int $objectId,
		Request $request,
		TranslatableTargetRegistry $targetRegistry,
		TranslationDriftService $driftService,
		TranslationMemoryService $memoryService,
		?ContentPublishingManager $publishingManager = null,
	): JsonResponse {
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->noStoreJson(['error' => 'MFA verification required.'], Response::HTTP_UNAUTHORIZED);
		}
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$user = $this->getUser();
		if (!$site instanceof Site || !$user instanceof User) {
			return $this->noStoreJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}
		$provider = $targetRegistry->get($objectType);
		$object = $provider?->loadObject((int) $site->getId(), $objectId);
		if (null === $provider || null === $object) {
			return $this->noStoreJson(['error' => 'Target object not found.'], Response::HTTP_NOT_FOUND);
		}

		$accessContext = 'customcontententry' === $objectType ? 'object' : $objectType;
		if (!$this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'write', $object)) {
			return $this->noStoreJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		$sourceLocale = is_string($body['sourceLocale'] ?? null) ? trim($body['sourceLocale']) : $driftService->resolveSourceLocale($site, $object);
		$targetLocale = is_string($body['targetLocale'] ?? null) ? trim($body['targetLocale']) : '';
		$translations = is_array($body['translations'] ?? null) ? $body['translations'] : [];
		$publish = (bool) ($body['publish'] ?? false);
		$submitForReview = (bool) ($body['submitForReview'] ?? false);
		$ifMatch = is_string($body['ifMatchVersion'] ?? null) ? $body['ifMatchVersion'] : null;

		if ('' === $targetLocale || [] === $translations) {
			return $this->noStoreJson(['error' => 'targetLocale and translations map are required.'], Response::HTTP_BAD_REQUEST);
		}
		if ($targetLocale === $sourceLocale) {
			return $this->noStoreJson(['error' => 'targetLocale must differ from sourceLocale.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if ($publish && !$this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'publish', $object)) {
			return $this->noStoreJson(['error' => 'Publish permission required to publish target locale.'], Response::HTTP_FORBIDDEN);
		}

		$cleanMap = [];
		foreach ($translations as $unitId => $text) {
			if (is_string($unitId) && is_string($text)) {
				$cleanMap[$unitId] = $text;
			}
		}

		$result = $provider->applyTranslations($object, $targetLocale, $cleanMap, $user, $publish, $ifMatch);
		if (!$result->ok) {
			return $this->noStoreJson(['ok' => false, 'error' => $result->error, 'warnings' => $result->warnings], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$sourceUnits = $provider->extractUnits($object, $sourceLocale, $targetLocale, preferDraft: true);
			foreach ($sourceUnits as $u) {
				if (isset($cleanMap[$u->unitId]) && '' !== trim($cleanMap[$u->unitId])) {
					$memoryService->upsertEntry((int) $site->getId(), $sourceLocale, $targetLocale, $u->sourceText, $cleanMap[$u->unitId], 'human', actor: $user, recordAudit: false);
				}
			}
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$submitted = false;
		$warnings = $result->warnings;
		if ($submitForReview && !$publish && null !== $publishingManager) {
			try {
				$pubState = $publishingManager->getStatus($objectType, $objectId, $user);
				if ('published' === ($pubState['place'] ?? null)) {
					$publishingManager->applyTransition($objectType, $objectId, 'start_new_draft', [], $user);
				}
				$publishingManager->applyTransition($objectType, $objectId, 'submit_for_review', [], $user);
				$submitted = true;
			} catch (\Throwable $e) {
				$warnings[] = 'Draft saved, but could not submit for editorial review: '.$e->getMessage();
			}
		}

		$state = $driftService->refreshObjectLocale(
			$site,
			$objectType,
			$object,
			$sourceLocale,
			$targetLocale,
			aiGenerated: false,
			markSyncedToCurrentSource: true,
			isPublished: $result->published,
			inReview: $submitted,
		);

		return $this->noStoreJson([
			'ok' => true,
			'appliedUnits' => $result->appliedUnits,
			'version' => $result->version,
			'published' => $result->published,
			'submittedForReview' => $submitted,
			'state' => $state,
			'warnings' => $warnings,
		]);
	}

	#[Route('/{objectType}/{objectId}/ai-draft', name: 'api_editor_translation_ai_draft', requirements: ['objectId' => '\d+'], methods: ['POST'])]
	public function aiDraft(
		string $objectType,
		int $objectId,
		Request $request,
		TranslatableTargetRegistry $targetRegistry,
		TranslationDriftService $driftService,
		AiDraftTranslationOrchestrator $orchestrator,
	): JsonResponse {
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->noStoreJson(['error' => 'MFA verification required.'], Response::HTTP_UNAUTHORIZED);
		}
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$user = $this->getUser();
		if (!$site instanceof Site || !$user instanceof User) {
			return $this->noStoreJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}
		$provider = $targetRegistry->get($objectType);
		$object = $provider?->loadObject((int) $site->getId(), $objectId);
		if (null === $object) {
			return $this->noStoreJson(['error' => 'Target object not found.'], Response::HTTP_NOT_FOUND);
		}

		$accessContext = 'customcontententry' === $objectType ? 'object' : $objectType;
		if (!$this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'write', $object)) {
			return $this->noStoreJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		$sourceLocale = is_string($body['sourceLocale'] ?? null) ? trim($body['sourceLocale']) : $driftService->resolveSourceLocale($site, $object);
		$targetLocale = is_string($body['targetLocale'] ?? null) ? trim($body['targetLocale']) : '';
		$unitIds = is_array($body['unitIds'] ?? null) ? array_values(array_filter($body['unitIds'], 'is_string')) : null;
		$submitForReview = (bool) ($body['submitForReview'] ?? false);

		if ('' === $targetLocale || $targetLocale === $sourceLocale) {
			return $this->noStoreJson(['error' => 'A valid targetLocale distinct from sourceLocale is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$result = $orchestrator->translateObject($site, $objectType, $object, $sourceLocale, $targetLocale, $user, $unitIds, $submitForReview);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->noStoreJson($result, $result['ok'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function noStoreJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
