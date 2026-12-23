<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Controller\Public;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Geo\GeoResolverInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\ExperimentsBundle;
use iikiti\Extension\Experiments\Message\RecordExperimentEventMessage;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;
use iikiti\Extension\Experiments\Service\DeterministicBucketer;
use iikiti\Extension\Experiments\Service\EcommerceSegmentResolver;
use iikiti\Extension\Experiments\Service\ExperimentConsentResolver;
use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use iikiti\Extension\Experiments\Service\VisitorContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public endpoints for server-side segment evaluation, public page-variant delivery, and conversion beacons.
 */
#[RequiresPlugin(ExperimentsBundle::PLUGIN_SLUG)]
#[Route('/_iikiti/experiments')]
final class ExperimentPublicController extends AbstractController
{
	private const int MAX_BEACON_BYTES = 16384;

	public function __construct(
		private readonly ExperimentRepository $repository,
		private readonly DeterministicBucketer $bucketer,
		private readonly ExperimentConsentResolver $consentResolver,
		private readonly PersonalizationRuleEvaluator $ruleEvaluator,
		private readonly EcommerceSegmentResolver $ecommerceResolver,
		private readonly UserGroupMembershipService $groupMembershipService,
		private readonly MessageBusInterface $messageBus,
		private readonly EntityManagerInterface $entityManager,
		private readonly ContentObjectAccessGuard $accessGuard,
		#[Autowire(service: 'limiter.experiments_public_beacon')]
		private readonly RateLimiterFactory $beaconLimiter,
		#[Autowire(service: 'limiter.experiments_public_evaluate')]
		private readonly RateLimiterFactory $evaluateLimiter,
		#[Autowire(service: 'limiter.experiments_public_page_variant')]
		private readonly RateLimiterFactory $pageVariantLimiter,
		private readonly ?RichTextSanitizer $richTextSanitizer = null,
		private readonly ?GeoResolverInterface $geoResolver = null,
	) {
	}

	/**
	 * Evaluates server-only segments (`user_group`, `ecommerce`) for requested running experiments.
	 * Always returns `Cache-Control: private, no-store`.
	 */
	#[Route('/evaluate', name: 'iikiti_experiments_public_evaluate', methods: ['POST'])]
	public function evaluate(Request $request): JsonResponse
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return $this->noStoreJson(['assignments' => []], Response::HTTP_OK);
		}
		$siteId = (int) $site->getId();

		if ($error = $this->guardJsonSameOriginPost($request)) {
			return $error;
		}
		if (!$this->evaluateLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_BEACON_BYTES) {
			return $this->noStoreJson(['error' => 'Payload too large.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}
		$payload = json_decode($raw, true);
		if (!is_array($payload)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$slugs = is_array($payload['slugs'] ?? null) ? array_values(array_filter($payload['slugs'], 'is_string')) : [];
		$utm = is_array($payload['utm'] ?? null) ? array_filter($payload['utm'], 'is_string') : [];

		$running = $this->repository->findRunningForSite($siteId);
		$candidates = [];
		$needsServerSignals = false;
		$exclusionGroups = [];
		foreach ($running as $exp) {
			if (null !== $exp->getExclusionGroup()) {
				$exclusionGroups[$exp->getExclusionGroup()][] = $exp->getSlug();
			}
			if ([] !== $slugs && !in_array($exp->getSlug(), $slugs, true)) {
				continue;
			}
			$candidates[] = $exp;
			if ($this->ruleEvaluator->requiresServerEvaluation($exp)) {
				$needsServerSignals = true;
			}
		}

		$user = $this->getUser();
		$authenticatedUser = $user instanceof User ? $user : null;
		$userId = $authenticatedUser?->getId();
		$groupIds = ($needsServerSignals && null !== $userId) ? $this->groupMembershipService->getEffectiveGroupIdsForUser($userId) : [];
		$ecommerce = $needsServerSignals ? $this->ecommerceResolver->resolve($site, $userId, $request) : [];
		$context = new VisitorContext(
			userId: $userId,
			userGroupIds: $groupIds,
			locale: $request->getLocale(),
			utm: $utm,
			ecommerce: $ecommerce,
			geo: $needsServerSignals ? $this->geoResolver?->resolve($request) : null,
		);

		$consentState = $this->consentResolver->resolve($request, $site);
		$subjectKey = $consentState->getSubjectKey($userId);

		$assignments = [];
		foreach ($candidates as $experiment) {
			$exclGroup = $experiment->getExclusionGroup();
			if (null !== $exclGroup && isset($exclusionGroups[$exclGroup])) {
				$winnerSlug = $this->bucketer->selectExclusionGroupExperiment($siteId, $exclGroup, $subjectKey, $exclusionGroups[$exclGroup]);
				if ($winnerSlug !== $experiment->getSlug()) {
					continue;
				}
			}

			$selectedKey = $this->resolveVariantKey($experiment, $context, $subjectKey);
			if (null === $selectedKey) {
				continue;
			}
			$variant = $experiment->findVariantByKey($selectedKey);
			if (null === $variant) {
				continue;
			}

			$variantPayload = $variant->getPayloadJson();
			if (!$this->isVariantPayloadAccessible($variantPayload, $site, $authenticatedUser, false)) {
				continue;
			}

			$renderedHtml = null;
			if (is_string($variantPayload['html'] ?? null) && '' !== $variantPayload['html']) {
				$renderedHtml = null !== $this->richTextSanitizer ?
					$this->richTextSanitizer->sanitize($variantPayload['html']) :
					strip_tags($variantPayload['html'], '<p><a><strong><em><span><div><h1><h2><h3><h4><ul><ol><li><img><button>');
			}

			$assignments[$experiment->getSlug()] = [
				'variantKey' => $variant->getVariantKey(),
				'isControl' => $variant->isControl(),
				'html' => $renderedHtml,
				'payload' => $variantPayload,
			];
		}

		return $this->noStoreJson([
			'consented' => $consentState->consented,
			'assignments' => $assignments,
		]);
	}

	/**
	 * Serves public page-level experiment variant metadata/payload.
	 * Hardened: rate-limited, enforces active site_id scoping, running status (except authorized editor/manager preview),
	 * rejects server-evaluated (`user_group`/`ecommerce`) experiments, and enforces ContentObjectAccessGuard.
	 */
	#[Route('/page-variant/{slug}/{variantKey}', name: 'iikiti_experiments_public_page_variant', methods: ['GET'])]
	public function pageVariant(Request $request, string $slug, string $variantKey): JsonResponse
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return $this->noStoreJson(['error' => 'Site context unavailable.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) $site->getId();

		if (!$this->pageVariantLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$experiment = $this->repository->findBySlugForSite($siteId, $slug);
		if (null === $experiment || Experiment::SCOPE_PAGE !== $experiment->getScope()) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->getUser();
		$authenticatedUser = $user instanceof User ? $user : null;
		$isAuthorizedPreview = null !== $authenticatedUser && ($this->isGranted('ROLE_SITE_MANAGER') || $this->isGranted('ROLE_CONTENT_EDITOR'));
		if (Experiment::STATUS_RUNNING !== $experiment->getStatus() && !$isAuthorizedPreview) {
			return $this->noStoreJson(['error' => 'Experiment is not active.'], Response::HTTP_NOT_FOUND);
		}

		if ($this->ruleEvaluator->requiresServerEvaluation($experiment) && !$isAuthorizedPreview) {
			return $this->noStoreJson(['error' => 'Variant requires server-side evaluation.'], Response::HTTP_FORBIDDEN);
		}

		$variant = $experiment->findVariantByKey($variantKey);
		if (null === $variant) {
			return $this->noStoreJson(['error' => 'Variant not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $variant->getPayloadJson();
		if (!$this->isVariantPayloadAccessible($payload, $site, $authenticatedUser, $isAuthorizedPreview)) {
			return $this->noStoreJson(['error' => 'Variant page is not available.'], Response::HTTP_NOT_FOUND);
		}

		return $this->noStoreJson([
			'slug' => $experiment->getSlug(),
			'variantKey' => $variant->getVariantKey(),
			'deliveryMode' => $experiment->getDeliveryMode(),
			'payload' => $payload,
		]);
	}

	/**
	 * Records exposure and CTA-click/page-view conversion beacons.
	 * Hardened: rate-limited, requires application/json + same-origin, bounded payload size,
	 * verifies active site_id + running experiment/variant/goal ownership, and computes dedup_key strictly server-side.
	 */
	#[Route('/beacon', name: 'iikiti_experiments_public_beacon', methods: ['POST'])]
	public function beacon(Request $request): Response
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'private, no-store']);
		}
		$siteId = (int) $site->getId();

		if ($error = $this->guardJsonSameOriginPost($request)) {
			return $error;
		}
		if (!$this->beaconLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$raw = $request->getContent();
		if ('' === $raw || strlen($raw) > self::MAX_BEACON_BYTES) {
			return $this->noStoreJson(['error' => 'Invalid beacon size.'], Response::HTTP_BAD_REQUEST);
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$events = is_array($decoded['events'] ?? null) ? array_slice($decoded['events'], 0, 20) : [$decoded];
		$consentState = $this->consentResolver->resolve($request, $site);
		$user = $this->getUser();
		$userId = $user instanceof User ? $user->getId() : null;
		$subjectKey = $consentState->getSubjectKey($userId);
		$utcDate = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d');
		$dailySecret = $this->consentResolver->dailySiteSecret($siteId, $utcDate);

		$runningBySlug = [];
		foreach ($this->repository->findRunningForSite($siteId) as $exp) {
			$runningBySlug[$exp->getSlug()] = $exp;
		}

		foreach ($events as $item) {
			if (!is_array($item)) {
				continue;
			}
			$expSlug = is_string($item['experiment'] ?? null) ? $item['experiment'] : '';
			$variantKey = is_string($item['variant'] ?? null) ? $item['variant'] : '';
			$goalKey = is_string($item['goal'] ?? null) && '' !== $item['goal'] ? $item['goal'] : null;

			$experiment = $runningBySlug[$expSlug] ?? null;
			if (null === $experiment || null === $experiment->getId()) {
				continue;
			}
			$variant = $experiment->findVariantByKey($variantKey);
			if (null === $variant || null === $variant->getId()) {
				continue;
			}

			$goalId = null;
			if (null !== $goalKey) {
				foreach ($experiment->getGoals() as $g) {
					if ($g->getGoalKey() === $goalKey && null !== $g->getId()) {
						$goalId = $g->getId();
						break;
					}
				}
				if (null === $goalId) {
					continue;
				}
			}

			$dedupKey = hash_hmac(
				'sha256',
				sprintf('beacon:%d:%d:%d:%d:%s:%s', $siteId, $experiment->getId(), $variant->getId(), $goalId ?? 0, $subjectKey, $utcDate),
				$dailySecret,
			);

			$this->messageBus->dispatch(new RecordExperimentEventMessage(
				siteId: $siteId,
				experimentId: $experiment->getId(),
				variantId: $variant->getId(),
				goalId: $goalId,
				bucketDate: $utcDate,
				consentState: $consentState->getConsentStateLabel(),
				dedupKey: $dedupKey,
			));
		}

		return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'private, no-store']);
	}

	private function guardJsonSameOriginPost(Request $request): ?JsonResponse
	{
		$contentType = strtolower((string) $request->headers->get('Content-Type', ''));
		if (!str_starts_with($contentType, 'application/json')) {
			return $this->noStoreJson(['error' => 'Content-Type must be application/json.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}

		$fetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site', '')));
		if ('' !== $fetchSite && !in_array($fetchSite, ['same-origin', 'none'], true)) {
			return $this->noStoreJson(['error' => 'Cross-site requests are not allowed.'], Response::HTTP_FORBIDDEN);
		}

		$origin = trim((string) $request->headers->get('Origin', ''));
		if ('' !== $origin && strtolower($origin) !== strtolower($request->getSchemeAndHttpHost())) {
			return $this->noStoreJson(['error' => 'Origin mismatch.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/** @param array<string, mixed> $payload */
	private function isVariantPayloadAccessible(array $payload, Site $site, ?User $user, bool $isAuthorizedPreview): bool
	{
		$targetPageId = is_numeric($payload['pageId'] ?? null) ? (int) $payload['pageId'] : null;
		if (null === $targetPageId || $targetPageId <= 0) {
			return true;
		}

		$page = $this->entityManager->find(Page::class, $targetPageId);
		if (!$page instanceof Page || (int) $page->getSiteId() !== (int) $site->getId()) {
			return false;
		}

		if ($isAuthorizedPreview) {
			return $this->accessGuard->canView($user, $page, $site);
		}

		return $this->accessGuard->isPubliclyLive($page);
	}

	private function resolveVariantKey(Experiment $experiment, VisitorContext $context, string $subjectKey): ?string
	{
		if (Experiment::KIND_PERSONALIZATION === $experiment->getKind()) {
			$controlKey = null;
			foreach ($experiment->getVariants() as $variant) {
				if ($variant->isControl()) {
					$controlKey = $variant->getVariantKey();
					continue;
				}
				if ($this->ruleEvaluator->matches($variant->getRulesJson(), $context)) {
					return $variant->getVariantKey();
				}
			}

			return $controlKey;
		}

		if (!$this->bucketer->isInTrafficAllocation($experiment->getBucketingSalt(), $subjectKey, $experiment->getTrafficAllocationBps())) {
			return $experiment->getControlVariant()?->getVariantKey();
		}

		$inputs = [];
		foreach ($experiment->getVariants() as $variant) {
			$inputs[] = ['key' => $variant->getVariantKey(), 'weightBps' => $variant->getWeightBps()];
		}

		return $this->bucketer->selectVariant($experiment->getBucketingSalt(), $subjectKey, $inputs);
	}

	/** @param array<string, mixed> $data */
	private function noStoreJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
	}
}
