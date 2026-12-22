<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Controller\Public;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;
use iikiti\Extension\PopupsAndBanners\Repository\PopupDailyRollupRepository;
use iikiti\Extension\PopupsAndBanners\Service\PopupContentRenderer;
use iikiti\Extension\PopupsAndBanners\Service\PopupExperimentBridge;
use iikiti\Extension\PopupsAndBanners\Service\PopupTargetingEvaluator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/_iikiti/popups')]
final class PopupsPublicController extends AbstractController
{
	private const array VALID_METRICS = ['impression', 'dismiss', 'click', 'conversion'];
	private const int MAX_POST_BODY_BYTES = 16384;

	public function __construct(
		private readonly PopupCampaignRepository $campaignRepository,
		private readonly PopupDailyRollupRepository $rollupRepository,
		private readonly PopupContentRenderer $contentRenderer,
		private readonly PopupTargetingEvaluator $targetingEvaluator,
		private readonly PopupExperimentBridge $experimentBridge,
		private readonly ConsentGateInterface $consentGate,
		private readonly PublishedContentContext $publishedContext,
		private readonly ?PluginActivationChecker $activationChecker = null,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		#[Autowire(service: 'limiter.popups_public_render')]
		private readonly ?RateLimiterFactory $renderLimiter = null,
		#[Autowire(service: 'limiter.popups_public_evaluate')]
		private readonly ?RateLimiterFactory $evaluateLimiter = null,
		#[Autowire(service: 'limiter.popups_public_beacon')]
		private readonly ?RateLimiterFactory $beaconLimiter = null,
		private readonly ?UserGroupMembershipService $groupMembershipService = null,
	) {
	}

	#[Route('/render/{slug}', name: 'public_popups_render', requirements: ['slug' => '[a-zA-Z0-9_-]{1,128}'], methods: ['GET'])]
	public function renderCampaign(string $slug, Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite();
		if (!$site instanceof Site) {
			return $this->noStoreJson(['error' => 'Unavailable.'], Response::HTTP_NOT_FOUND);
		}

		$siteId = (int) $site->getId();
		if (!$this->consumeRateLimit($this->renderLimiter, $request, $siteId)) {
			return $this->noStoreJson(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$campaign = $this->publishedContext->runLiveOnly(
			fn (): ?PopupCampaign => $this->campaignRepository->findBySiteAndSlug($siteId, $slug, true),
		);

		if (!$campaign instanceof PopupCampaign || !$campaign->isWithinSchedule()) {
			return $this->noStoreJson(['error' => 'Popup not found.'], Response::HTTP_NOT_FOUND);
		}

		$targetingRules = $campaign->getTargetingRules();
		$requiresServerEval = $this->targetingEvaluator->requiresServerEvaluation($targetingRules);

		// Enforce server-side targeting authorization without falsely rejecting combined client predicates (e.g. url.path).
		if ($requiresServerEval) {
			$evalContext = $this->buildServerEvalContext([]);
			if (!$this->targetingEvaluator->matchesServerPredicatesOnly($targetingRules, $evalContext)) {
				return $this->noStoreJson(['error' => 'Popup not found.'], Response::HTTP_NOT_FOUND);
			}
		}

		$isServerScoped = $requiresServerEval || null !== $campaign->getExperimentId();
		$variantKey = 'default';
		$blocksOverride = null;
		if (null !== $campaign->getExperimentId()) {
			$variant = $this->experimentBridge->resolveVariant($campaign, $request, $site);
			if (null !== $variant) {
				$variantKey = $variant['variantKey'];
				if (is_array($variant['payload']['blocks'] ?? null)) {
					$blocksOverride = $variant['payload']['blocks'];
				}
			}
		}

		$rendered = $this->contentRenderer->render($campaign, $site, $request, $blocksOverride);
		$hasEmbed = $this->contentRenderer->containsEmbed($rendered['html']);
		// Wrap embeds strictly AFTER rendering/caching so consent state never poisons cached markup.
		$safeHtml = $this->contentRenderer->applyEmbedConsent($rendered['html'], $campaign, $site, $request);

		$payload = [
			'id' => (int) ($campaign->getId() ?? 0),
			'slug' => $campaign->getSlug(),
			'variantKey' => $variantKey,
			'html' => $safeHtml,
			'css' => $rendered['css'],
		];

		$response = new JsonResponse($payload);
		// Embed-containing responses depend on per-visitor consent state and must never be publicly cached.
		if ($isServerScoped || $hasEmbed) {
			$response->headers->set('Cache-Control', 'private, no-store');
		} else {
			$etag = hash('sha256', json_encode($payload, \JSON_THROW_ON_ERROR));
			$response->setEtag($etag);
			$response->setPublic();
			$response->setMaxAge(60);
			$response->isNotModified($request);
		}

		return $response;
	}

	#[Route('/evaluate', name: 'public_popups_evaluate', methods: ['POST'])]
	public function evaluate(Request $request): JsonResponse
	{
		if (!$this->passesSecFetchSite($request)) {
			return $this->noStoreJson(['error' => 'Cross-site request rejected.'], Response::HTTP_FORBIDDEN);
		}

		$site = $this->resolveActiveSite();
		if (!$site instanceof Site) {
			return $this->noStoreJson(['error' => 'Unavailable.'], Response::HTTP_NOT_FOUND);
		}

		$siteId = (int) $site->getId();
		if (!$this->consumeRateLimit($this->evaluateLimiter, $request, $siteId)) {
			return $this->noStoreJson(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_POST_BODY_BYTES) {
			return $this->noStoreJson(['error' => 'Payload too large.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}

		$body = json_decode($raw, true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$slugs = is_array($body['slugs'] ?? null) ?
			array_values(array_filter(array_slice($body['slugs'], 0, 20), 'is_string')) :
			[];
		$clientContext = is_array($body['context'] ?? null) ? $body['context'] : [];
		$evalContext = $this->buildServerEvalContext($clientContext);

		$campaignsBySlug = $this->publishedContext->runLiveOnly(
			fn (): array => $this->campaignRepository->findBySiteAndSlugs($siteId, $slugs, true),
		);

		$decisions = [];
		foreach ($campaignsBySlug as $campaign) {
			if (!$campaign->isWithinSchedule()) {
				continue;
			}

			$matched = $this->targetingEvaluator->matches($campaign->getTargetingRules(), $evalContext);
			$variantKey = 'default';
			if ($matched && null !== $campaign->getExperimentId()) {
				$variant = $this->experimentBridge->resolveVariant($campaign, $request, $site);
				if (null !== $variant) {
					$variantKey = $variant['variantKey'];
				}
			}

			$decisions[$campaign->getSlug()] = [
				'eligible' => $matched,
				'variantKey' => $variantKey,
			];
		}

		return $this->noStoreJson(['decisions' => $decisions]);
	}

	#[Route('/beacon', name: 'public_popups_beacon', methods: ['POST'])]
	public function beacon(Request $request): Response
	{
		if (!$this->passesSecFetchSite($request)) {
			return $this->noStoreEmpty(Response::HTTP_FORBIDDEN);
		}

		$site = $this->resolveActiveSite();
		if (!$site instanceof Site) {
			return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
		}

		$siteId = (int) $site->getId();
		if (!$this->consumeRateLimit($this->beaconLimiter, $request, $siteId)) {
			return $this->noStoreEmpty(Response::HTTP_TOO_MANY_REQUESTS);
		}

		// Fail closed on GPC or missing analytics consent.
		$gpc = '1' === trim($request->headers->get('Sec-GPC', ''));
		if ($gpc || !$this->consentGate->isCategoryAllowed($request, $site, ConsentCategory::ANALYTICS)) {
			return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
		}

		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_POST_BODY_BYTES) {
			return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
		}

		$body = json_decode($raw, true);
		if (!is_array($body)) {
			return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
		}

		$slug = is_string($body['slug'] ?? null) ? trim($body['slug']) : '';
		$metric = is_string($body['metric'] ?? null) ? trim($body['metric']) : '';
		$rawVariantKey = is_string($body['variantKey'] ?? null) ? substr(trim($body['variantKey']), 0, 64) : 'default';
		$goalKey = is_string($body['goalKey'] ?? null) ? substr(trim($body['goalKey']), 0, 64) : 'default';
		$urlPath = is_string($body['urlPath'] ?? null) ? substr(trim($body['urlPath']), 0, 255) : '/';

		if ('' === $slug || !in_array($metric, self::VALID_METRICS, true)) {
			return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
		}

		$campaign = $this->publishedContext->runLiveOnly(
			fn (): ?PopupCampaign => $this->campaignRepository->findBySiteAndSlug($siteId, $slug, true),
		);
		if (!$campaign instanceof PopupCampaign || null === $campaign->getId()) {
			return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
		}

		// Prevent rollup table bloat from arbitrary attacker-supplied variant keys.
		$validVariants = $this->experimentBridge->getValidVariantKeys($siteId, $campaign->getExperimentId());
		$variantKey = in_array($rawVariantKey, $validVariants, true) ? $rawVariantKey : 'default';

		$this->rollupRepository->increment($siteId, (int) $campaign->getId(), $metric, $variantKey);

		if ('conversion' === $metric && null !== $this->pipelineDispatcher) {
			$this->pipelineDispatcher->dispatch(
				siteId: $siteId,
				triggerKey: 'popups.converted',
				triggerPayload: [
					'campaignId' => (int) $campaign->getId(),
					'slug' => $campaign->getSlug(),
					'type' => $campaign->getPopupType(),
					'goalKey' => $goalKey,
					'variantKey' => $variantKey,
					'siteId' => $siteId,
					'urlPath' => $urlPath,
				],
			);
		}

		return $this->noStoreEmpty(Response::HTTP_NO_CONTENT);
	}

	/**
	 * @param array<string, mixed> $clientContext
	 *
	 * @return array<string, mixed>
	 */
	private function buildServerEvalContext(array $clientContext): array
	{
		$user = $this->getUser();
		$userGroupIds = [];
		if ($user instanceof User) {
			$userId = $user->getId();
			if (null !== $this->groupMembershipService && null !== $userId) {
				$userGroupIds = array_merge($userGroupIds, $this->groupMembershipService->getEffectiveGroupIdsForUser((int) $userId));
			}
			$rawGroups = $user->getProperties()->get('groups')?->getValue();
			if (is_array($rawGroups)) {
				$userGroupIds = array_merge($userGroupIds, array_map('intval', $rawGroups));
			}
			$userGroupIds = array_values(array_unique($userGroupIds));
		}

		return array_merge($clientContext, [
			'user_group' => $userGroupIds,
		]);
	}

	private function consumeRateLimit(?RateLimiterFactory $factory, Request $request, int $siteId): bool
	{
		if (null === $factory) {
			return true;
		}
		$key = sprintf('%d:%s', $siteId, $request->getClientIp() ?? 'unknown');

		return $factory->create($key)->consume(1)->isAccepted();
	}

	private function resolveActiveSite(): ?Site
	{
		if (!SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (null === $site->getId()) {
			return null;
		}
		$active = null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(PopupsAndBannersBundle::PLUGIN_SLUG, $site) :
			in_array(PopupsAndBannersBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);

		return $active ? $site : null;
	}

	private function passesSecFetchSite(Request $request): bool
	{
		$secFetchSite = strtolower($request->headers->get('Sec-Fetch-Site') ?? '');

		return '' === $secFetchSite || in_array($secFetchSite, ['same-origin', 'same-site', 'none'], true);
	}

	/** @param array<string, mixed> $data */
	private function noStoreJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function noStoreEmpty(int $status): Response
	{
		$response = new Response(null, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
