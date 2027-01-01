<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Controller\Api\Public;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\DigitalAssetCollection;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\BrandPortal\Entity\BrandPortal;
use iikiti\Extension\BrandPortal\Entity\BrandReviewFeedback;
use iikiti\Extension\BrandPortal\Entity\BrandShareLink;
use iikiti\Extension\BrandPortal\Service\BrandDerivativeRenderer;
use iikiti\Extension\BrandPortal\Service\BrandKitResolver;
use iikiti\Extension\BrandPortal\Service\BrandZipBundleBuilder;
use iikiti\Extension\BrandPortal\Service\DownloadRequestWorkflowService;
use iikiti\Extension\BrandPortal\Service\ShareLinkAccessService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/public/brand-portal')]
final class BrandPortalPublicController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ShareLinkAccessService $accessService,
		private readonly BrandKitResolver $kitResolver,
		private readonly BrandDerivativeRenderer $derivativeRenderer,
		private readonly BrandZipBundleBuilder $zipBuilder,
		private readonly DownloadRequestWorkflowService $downloadWorkflow,
		#[Autowire(service: 'limiter.brand_portal_unlock')]
		private readonly RateLimiterFactoryInterface $unlockLimiter,
		#[Autowire(service: 'limiter.brand_portal_download_request')]
		private readonly RateLimiterFactoryInterface $downloadRequestLimiter,
		#[Autowire(service: 'limiter.brand_portal_feedback')]
		private readonly RateLimiterFactoryInterface $feedbackLimiter,
		#[Autowire(service: 'limiter.brand_portal_derivative_render')]
		private readonly RateLimiterFactoryInterface $derivativeLimiter,
		#[Autowire(service: 'limiter.brand_portal_zip_download')]
		private readonly RateLimiterFactoryInterface $zipLimiter,
	) {
	}

	#[Route('/portals/{slug}', name: 'api_public_brand_portal_show', methods: ['GET'])]
	public function showPortal(string $slug, Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite(allowShareTokenBypass: false);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$portal = $this->accessService->findEnabledPortal($slug, $site);
		if (!$portal instanceof BrandPortal) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$siteId = (int) ($site->getId() ?? 0);
		if ($portal->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'portal', $portal->getId() ?? 0, $portal->getPasscodeHash())) {
			return $this->noStoreJson(['passcodeRequired' => true, 'title' => $portal->getTitle()], Response::HTTP_FORBIDDEN);
		}

		return $this->noStoreJson($this->kitResolver->resolvePublicKit($portal, $site));
	}

	#[Route('/portals/{slug}/unlock', name: 'api_public_brand_portal_unlock', methods: ['POST'])]
	public function unlockPortal(string $slug, Request $request): JsonResponse
	{
		$csrfError = $this->checkPublicPostRequest($request);
		if (null !== $csrfError) {
			return $csrfError;
		}
		$site = $this->resolveActiveSite(allowShareTokenBypass: false);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$portal = $this->accessService->findEnabledPortal($slug, $site);
		if (!$portal instanceof BrandPortal || !$portal->requiresPasscode()) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$key = ($request->getClientIp() ?? 'unknown').':portal:'.$portal->getId();
		if (!$this->unlockLimiter->create($key)->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many unlock attempts.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$data = json_decode($request->getContent(), true);
		$passcode = is_array($data) && is_string($data['passcode'] ?? null) ? $data['passcode'] : '';
		if (!$this->accessService->verifyPasscode($passcode, $portal->getPasscodeHash())) {
			return $this->noStoreJson(['error' => 'Invalid passcode.'], Response::HTTP_FORBIDDEN);
		}

		$response = $this->noStoreJson(['unlocked' => true]);
		$response->headers->setCookie($this->accessService->createUnlockCookie(
			(int) ($site->getId() ?? 0),
			'portal',
			$portal->getId() ?? 0,
			(string) $portal->getPasscodeHash(),
			$request->isSecure(),
		));

		return $response;
	}

	#[Route('/portals/{slug}/tokens.dtcg.json', name: 'api_public_brand_portal_dtcg', methods: ['GET'])]
	public function exportDtcg(string $slug, Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite(allowShareTokenBypass: false);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$portal = $this->accessService->findEnabledPortal($slug, $site);
		if (!$portal instanceof BrandPortal) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		if ($portal->requiresPasscode() && !$this->accessService->isUnlocked($request, (int) ($site->getId() ?? 0), 'portal', $portal->getId() ?? 0, $portal->getPasscodeHash())) {
			return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
		}

		$dtcg = $this->kitResolver->exportDtcg($portal, $site);
		if (null === $dtcg) {
			return $this->noStoreJson(['error' => 'Design Tokens sync is not enabled for this portal.'], Response::HTTP_NOT_FOUND);
		}

		return $this->noStoreJson($dtcg);
	}

	#[Route('/share/{token}', name: 'api_public_brand_share_show', methods: ['GET'])]
	public function showShare(string $token, Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite(allowShareTokenBypass: true);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) ($site->getId() ?? 0);
		$link = $this->accessService->findValidShareLink($token, $site);
		if (!$link instanceof BrandShareLink) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		if ($link->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'share', $link->getId() ?? 0, $link->getPasscodeHash())) {
			return $this->noStoreJson(['passcodeRequired' => true, 'label' => $link->getLabel()], Response::HTTP_FORBIDDEN);
		}
		if (!$this->accessService->consumeView($link)) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$collection = $this->findSiteCollection($link->getCollectionId(), $siteId);
		if (!$collection instanceof DigitalAssetCollection) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$assets = [];
		foreach ($collection->getAssets() as $asset) {
			if (!$this->kitResolver->isAssetPermittedForSite($asset, $site)) {
				continue;
			}
			$assets[] = $this->kitResolver->serializeAssetForPublic($asset, 'shareToken='.urlencode($token));
		}

		$presets = array_values(array_filter(
			BrandPortal::DEFAULT_PRESETS,
			static fn (array $p): bool => in_array($p['key'], $link->getAllowedPresetKeys(), true),
		));

		$response = $this->noStoreJson([
			'id' => $link->getId(),
			'label' => $link->getLabel(),
			'expiresAt' => $link->getExpiresAt()->format(\DateTimeInterface::ATOM),
			'watermarkEnabled' => $link->isWatermarkEnabled(),
			'allowDownloads' => $link->isAllowDownloads(),
			'requireDownloadApproval' => $link->isRequireDownloadApproval(),
			'collection' => [
				'id' => $collection->getId(),
				'name' => $collection->getName(),
				'description' => $collection->getDescription(),
			],
			'assets' => $assets,
			'presets' => $presets,
		]);
		if (null !== $link->getMaxViews() && null !== $link->getId()) {
			$response->headers->setCookie($this->accessService->createViewGrantCookie(
				$siteId,
				$link->getId(),
				$request->isSecure(),
			));
		}

		return $response;
	}

	#[Route('/share/{token}/unlock', name: 'api_public_brand_share_unlock', methods: ['POST'])]
	public function unlockShare(string $token, Request $request): JsonResponse
	{
		$csrfError = $this->checkPublicPostRequest($request);
		if (null !== $csrfError) {
			return $csrfError;
		}
		$site = $this->resolveActiveSite(allowShareTokenBypass: true);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$link = $this->accessService->findValidShareLink($token, $site);
		if (!$link instanceof BrandShareLink || !$link->requiresPasscode()) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$key = ($request->getClientIp() ?? 'unknown').':share:'.$link->getId();
		if (!$this->unlockLimiter->create($key)->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many unlock attempts.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$data = json_decode($request->getContent(), true);
		$passcode = is_array($data) && is_string($data['passcode'] ?? null) ? $data['passcode'] : '';
		if (!$this->accessService->verifyPasscode($passcode, $link->getPasscodeHash())) {
			return $this->noStoreJson(['error' => 'Invalid passcode.'], Response::HTTP_FORBIDDEN);
		}

		$response = $this->noStoreJson(['unlocked' => true]);
		$response->headers->setCookie($this->accessService->createUnlockCookie(
			(int) ($site->getId() ?? 0),
			'share',
			$link->getId() ?? 0,
			(string) $link->getPasscodeHash(),
			$request->isSecure(),
		));

		return $response;
	}

	#[Route('/share/{token}/feedback', name: 'api_public_brand_share_feedback', methods: ['POST'])]
	public function submitFeedback(string $token, Request $request): JsonResponse
	{
		$csrfError = $this->checkPublicPostRequest($request);
		if (null !== $csrfError) {
			return $csrfError;
		}
		if (!$this->feedbackLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many feedback submissions.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$site = $this->resolveActiveSite(allowShareTokenBypass: true);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) ($site->getId() ?? 0);
		$link = $this->accessService->findValidShareLink($token, $site, $request, true);
		if (!$link instanceof BrandShareLink) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		if ($link->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'share', $link->getId() ?? 0, $link->getPasscodeHash())) {
			return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$assetId = (int) ($data['assetId'] ?? 0);
		$name = is_string($data['reviewerName'] ?? null) ? trim($data['reviewerName']) : '';
		$email = is_string($data['reviewerEmail'] ?? null) ? trim($data['reviewerEmail']) : '';
		$decision = is_string($data['decision'] ?? null) ? $data['decision'] : BrandReviewFeedback::DECISION_COMMENT;
		$comment = is_string($data['comment'] ?? null) ? trim($data['comment']) : '';

		if ($assetId <= 0 || '' === $name || false === filter_var($email, \FILTER_VALIDATE_EMAIL) || '' === $comment) {
			return $this->noStoreJson(['error' => 'assetId, reviewerName, valid reviewerEmail, and comment are required.'], Response::HTTP_BAD_REQUEST);
		}
		if (!$this->isAssetInCollection($assetId, $link->getCollectionId(), $siteId)) {
			return $this->noStoreJson(['error' => 'Asset not found in shared collection.'], Response::HTTP_NOT_FOUND);
		}

		$feedback = new BrandReviewFeedback(
			$siteId,
			$link->getId() ?? 0,
			$assetId,
			$name,
			$email,
			$decision,
			$comment,
		);
		$this->entityManager->persist($feedback);
		$this->entityManager->flush();

		return $this->noStoreJson($feedback->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/download-requests', name: 'api_public_brand_download_request_create', methods: ['POST'])]
	public function submitDownloadRequest(Request $request): JsonResponse
	{
		$csrfError = $this->checkPublicPostRequest($request);
		if (null !== $csrfError) {
			return $csrfError;
		}
		if (!$this->downloadRequestLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many download requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$shareToken = is_string($data['shareToken'] ?? null) ? trim($data['shareToken']) : '';
		$portalSlug = is_string($data['portalSlug'] ?? null) ? trim($data['portalSlug']) : '';

		$site = $this->resolveActiveSite(allowShareTokenBypass: '' !== $shareToken);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) ($site->getId() ?? 0);

		$name = is_string($data['requesterName'] ?? null) ? trim($data['requesterName']) : '';
		$email = is_string($data['requesterEmail'] ?? null) ? trim($data['requesterEmail']) : '';
		$reason = is_string($data['usageReason'] ?? null) ? trim($data['usageReason']) : '';
		$presetKey = is_string($data['presetKey'] ?? null) ? trim($data['presetKey']) : 'original';

		if ('' === $name || false === filter_var($email, \FILTER_VALIDATE_EMAIL) || '' === $reason) {
			return $this->noStoreJson(['error' => 'requesterName, valid requesterEmail, and usageReason are required.'], Response::HTTP_BAD_REQUEST);
		}

		$assetId = isset($data['assetId']) && is_numeric($data['assetId']) ? (int) $data['assetId'] : null;
		$collectionId = isset($data['collectionId']) && is_numeric($data['collectionId']) ? (int) $data['collectionId'] : null;
		if (null === $assetId && null === $collectionId) {
			return $this->noStoreJson(['error' => 'assetId or collectionId is required.'], Response::HTTP_BAD_REQUEST);
		}

		$portalId = null;
		$shareLinkId = null;

		if ('' !== $shareToken) {
			$link = $this->accessService->findValidShareLink($shareToken, $site, $request, true);
			if (!$link instanceof BrandShareLink) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if ($link->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'share', $link->getId() ?? 0, $link->getPasscodeHash())) {
				return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
			}
			$shareLinkId = $link->getId();
			$collectionId = $link->getCollectionId();
			if (null !== $assetId && !$this->isAssetInCollection($assetId, $link->getCollectionId(), $siteId)) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
		} elseif ('' !== $portalSlug) {
			$portal = $this->accessService->findEnabledPortal($portalSlug, $site);
			if (!$portal instanceof BrandPortal) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if ($portal->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'portal', $portal->getId() ?? 0, $portal->getPasscodeHash())) {
				return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
			}
			$portalId = $portal->getId();
			if (null !== $assetId && !$this->kitResolver->isAssetInPortal($assetId, $portal)) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if (null !== $collectionId && !in_array($collectionId, $portal->getFeaturedCollectionIds(), true)) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
		} else {
			return $this->noStoreJson(['error' => 'shareToken or portalSlug is required.'], Response::HTTP_BAD_REQUEST);
		}

		$req = $this->downloadWorkflow->createRequest(
			siteId: $siteId,
			requesterName: $name,
			requesterEmail: $email,
			usageReason: $reason,
			presetKey: $presetKey,
			assetId: $assetId,
			collectionId: $collectionId,
			portalId: $portalId,
			shareLinkId: $shareLinkId,
			requesterCompany: is_string($data['requesterCompany'] ?? null) ? $data['requesterCompany'] : null,
		);

		return $this->noStoreJson(['id' => $req->getId(), 'status' => $req->getStatus()], Response::HTTP_CREATED);
	}

	#[Route('/assets/{assetId}/preview', name: 'api_public_brand_asset_preview', methods: ['GET'], requirements: ['assetId' => '\d+'])]
	#[Route('/assets/{assetId}/download', name: 'api_public_brand_asset_download', methods: ['GET'], requirements: ['assetId' => '\d+'])]
	public function serveAsset(int $assetId, Request $request): Response
	{
		if (!$this->derivativeLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$asDownload = str_ends_with($request->getPathInfo(), '/download');
		$presetKey = $request->query->getString('preset', $asDownload ? 'original' : 'web_webp_1200');
		$shareToken = $request->query->getString('shareToken', '');
		$portalSlug = $request->query->getString('portalSlug', '');

		$site = $this->resolveActiveSite(allowShareTokenBypass: '' !== $shareToken);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) ($site->getId() ?? 0);

		$asset = $this->entityManager->find(AbstractDigitalAsset::class, $assetId);
		if (!$asset instanceof AbstractDigitalAsset || !$this->kitResolver->isAssetPermittedForSite($asset, $site)) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		if ('' !== $shareToken) {
			$link = $this->accessService->findValidShareLink($shareToken, $site, $request, true);
			if (!$link instanceof BrandShareLink) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if ($link->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'share', $link->getId() ?? 0, $link->getPasscodeHash())) {
				return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
			}
			if (!$this->isAssetInCollection($assetId, $link->getCollectionId(), $siteId)) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if ($asDownload && ($link->isRequireDownloadApproval() || !$this->accessService->consumeDownload($link))) {
				return $this->noStoreJson(['error' => 'Download approval required or limit reached.'], Response::HTTP_FORBIDDEN);
			}
			$preset = $this->derivativeRenderer->resolveAllowedPreset($presetKey, BrandPortal::DEFAULT_PRESETS, $link->getAllowedPresetKeys());
			if (null === $preset || (!$asDownload && 'original' === $preset['format'])) {
				return $this->noStoreJson(['error' => 'Preset not allowed.'], null === $preset ? Response::HTTP_BAD_REQUEST : Response::HTTP_FORBIDDEN);
			}

			return $this->derivativeRenderer->createAssetResponse(
				$request,
				$asset,
				$siteId,
				$preset,
				$link->isWatermarkEnabled(),
				$link->getWatermarkConfig(),
				$asDownload,
			);
		}

		if ('' !== $portalSlug) {
			$portal = $this->accessService->findEnabledPortal($portalSlug, $site);
			if (!$portal instanceof BrandPortal) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if ($portal->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'portal', $portal->getId() ?? 0, $portal->getPasscodeHash())) {
				return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
			}
			if (!$this->kitResolver->isAssetInPortal($assetId, $portal)) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			if ($asDownload && $portal->isRequireDownloadApproval()) {
				return $this->noStoreJson(['error' => 'Download approval required.'], Response::HTTP_FORBIDDEN);
			}
			$preset = $this->derivativeRenderer->resolveAllowedPreset($presetKey, $portal->getPresetSizes());
			if (null === $preset || (!$asDownload && 'original' === $preset['format'])) {
				return $this->noStoreJson(['error' => 'Preset not allowed.'], null === $preset ? Response::HTTP_BAD_REQUEST : Response::HTTP_FORBIDDEN);
			}

			return $this->derivativeRenderer->createAssetResponse(
				$request,
				$asset,
				$siteId,
				$preset,
				$portal->isWatermarkPreviews() && !$asDownload,
				$portal->getWatermarkConfig(),
				$asDownload,
			);
		}

		return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
	}

	#[Route('/share/{token}/download-zip', name: 'api_public_brand_share_download_zip', methods: ['GET'])]
	public function downloadShareZip(string $token, Request $request): Response
	{
		if (!$this->zipLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$site = $this->resolveActiveSite(allowShareTokenBypass: true);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) ($site->getId() ?? 0);
		$link = $this->accessService->findValidShareLink($token, $site, $request, true);
		if (!$link instanceof BrandShareLink) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		if ($link->requiresPasscode() && !$this->accessService->isUnlocked($request, $siteId, 'share', $link->getId() ?? 0, $link->getPasscodeHash())) {
			return $this->noStoreJson(['passcodeRequired' => true], Response::HTTP_FORBIDDEN);
		}
		// Prevent bypassing watermarking via raw ZIP archive downloads.
		if ($link->isWatermarkEnabled()) {
			return $this->noStoreJson(['error' => 'ZIP downloads are disabled for watermarked share links.'], Response::HTTP_FORBIDDEN);
		}
		if ($link->isRequireDownloadApproval() || !$this->accessService->consumeDownload($link)) {
			return $this->noStoreJson(['error' => 'Download approval required or limit reached.'], Response::HTTP_FORBIDDEN);
		}

		$collection = $this->findSiteCollection($link->getCollectionId(), $siteId);
		if (!$collection instanceof DigitalAssetCollection) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$permitted = [];
		foreach ($collection->getAssets() as $asset) {
			if ($this->kitResolver->isAssetPermittedForSite($asset, $site)) {
				$permitted[] = $asset;
			}
		}

		return $this->zipBuilder->buildZipResponse($permitted, $link->getLabel());
	}

	#[Route('/grants/{grantToken}/download', name: 'api_public_brand_grant_download', methods: ['GET'])]
	public function fulfillGrant(string $grantToken, Request $request): Response
	{
		if (!$this->derivativeLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$site = $this->resolveActiveSite(allowShareTokenBypass: true);
		if (null === $site) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) ($site->getId() ?? 0);
		$req = $this->downloadWorkflow->findAndConsumeGrant($grantToken, $siteId);
		if (null === $req) {
			return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		if (null !== $req->getAssetId()) {
			$asset = $this->entityManager->find(AbstractDigitalAsset::class, $req->getAssetId());
			if (!$asset instanceof AbstractDigitalAsset || !$this->kitResolver->isAssetPermittedForSite($asset, $site)) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			$preset = $this->derivativeRenderer->resolveAllowedPreset($req->getPresetKey(), BrandPortal::DEFAULT_PRESETS) ??
				BrandPortal::DEFAULT_PRESETS[count(BrandPortal::DEFAULT_PRESETS) - 1];

			return $this->derivativeRenderer->createAssetResponse($request, $asset, $siteId, $preset, false, null, true);
		}

		if (null !== $req->getCollectionId()) {
			$collection = $this->findSiteCollection($req->getCollectionId(), $siteId);
			if (!$collection instanceof DigitalAssetCollection) {
				return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
			}
			$permitted = [];
			foreach ($collection->getAssets() as $asset) {
				if ($this->kitResolver->isAssetPermittedForSite($asset, $site)) {
					$permitted[] = $asset;
				}
			}

			$bundleName = $collection->getName();

			return $this->zipBuilder->buildZipResponse($permitted, '' !== $bundleName ? $bundleName : 'approved-assets');
		}

		return $this->noStoreJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
	}

	private function checkPublicPostRequest(Request $request): ?JsonResponse
	{
		$contentType = strtolower($request->headers->get('Content-Type', ''));
		if (!str_contains($contentType, 'application/json')) {
			return $this->noStoreJson(['error' => 'Content-Type must be application/json.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}

		$fetchSite = strtolower($request->headers->get('Sec-Fetch-Site', ''));
		if ('cross-site' === $fetchSite) {
			return $this->noStoreJson(['error' => 'Cross-site requests are not allowed.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	private function findSiteCollection(int $collectionId, int $siteId): ?DigitalAssetCollection
	{
		$collection = $this->entityManager->find(DigitalAssetCollection::class, $collectionId);
		if (!$collection instanceof DigitalAssetCollection) {
			return null;
		}
		$colSiteId = (int) $collection->getSiteId();
		if (0 !== $colSiteId && $colSiteId !== $siteId) {
			return null;
		}

		return $collection;
	}

	private function isAssetInCollection(int $assetId, int $collectionId, int $siteId): bool
	{
		$collection = $this->findSiteCollection($collectionId, $siteId);
		if (!$collection instanceof DigitalAssetCollection) {
			return false;
		}
		foreach ($collection->getAssets() as $asset) {
			if ((int) ($asset->getId() ?? 0) === $assetId) {
				return true;
			}
		}

		return false;
	}

	private function resolveActiveSite(bool $allowShareTokenBypass): ?Site
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (!$this->activationChecker->isActiveForSite('iikiti-brand-portal', $site)) {
			return null;
		}
		if (!$allowShareTokenBypass && IntranetSiteConfig::fromSite($site)->isIntranetMode() && null === $this->getUser()) {
			return null;
		}

		return $site;
	}

	private function noStoreJson(mixed $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, [
			'Cache-Control' => 'private, no-store, max-age=0',
			'CDN-Cache-Control' => 'no-store',
			'X-Robots-Tag' => 'noindex, nofollow, noarchive',
			'Referrer-Policy' => 'no-referrer',
		]);
	}
}
