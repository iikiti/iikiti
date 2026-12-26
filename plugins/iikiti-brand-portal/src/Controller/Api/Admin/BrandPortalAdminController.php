<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Controller\Api\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\DigitalAssetCollection;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\BrandPortal\Entity\BrandDownloadRequest;
use iikiti\Extension\BrandPortal\Entity\BrandPortal;
use iikiti\Extension\BrandPortal\Entity\BrandReviewFeedback;
use iikiti\Extension\BrandPortal\Entity\BrandShareLink;
use iikiti\Extension\BrandPortal\Service\DownloadRequestWorkflowService;
use iikiti\Extension\BrandPortal\Service\ShareLinkAccessService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/brand-portal')]
#[IsGranted('ROLE_EDITOR')]
final class BrandPortalAdminController extends AbstractController
{
	/** @var list<string> */
	private const EDITOR_ROLES = ['ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	/** @var list<string> */
	private const ALLOWED_PRESET_FORMATS = ['png', 'jpg', 'jpeg', 'webp', 'avif', 'original'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteRepository $sites,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly PluginActivationChecker $activationChecker,
		private readonly DownloadRequestWorkflowService $downloadWorkflow,
		private readonly AuditRecorder $audit,
	) {
	}

	#[Route('/portals', name: 'api_admin_brand_portal_list', methods: ['GET'])]
	public function listPortals(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		/** @var list<BrandPortal> $portals */
		$portals = $this->entityManager->getRepository(BrandPortal::class)->findBy(
			['siteId' => (int) $site->getId()],
			['createdAt' => 'DESC'],
		);

		return $this->privateJson([
			'items' => array_map(static fn (BrandPortal $p): array => $p->toAdminArray(), $portals),
		]);
	}

	#[Route('/portals', name: 'api_admin_brand_portal_create', methods: ['POST'])]
	public function createPortal(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$slug = is_string($data['slug'] ?? null) ? BrandPortal::normalizeSlug($data['slug']) : '';
		$title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
		if ('' === $slug || '' === $title) {
			return $this->privateJson(['error' => 'slug and title are required.'], Response::HTTP_BAD_REQUEST);
		}

		$existing = $this->entityManager->getRepository(BrandPortal::class)->findOneBy([
			'siteId' => $siteId,
			'slug' => $slug,
		]);
		if ($existing instanceof BrandPortal) {
			return $this->privateJson(['error' => 'A Brand Portal with this slug already exists on this site.'], Response::HTTP_CONFLICT);
		}

		$portal = new BrandPortal($siteId, $slug, $title);
		$validationError = $this->applyPortalData($portal, $data, $siteId);
		if (null !== $validationError) {
			return $validationError;
		}

		$this->entityManager->persist($portal);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'A Brand Portal with this slug already exists on this site.'], Response::HTTP_CONFLICT);
		}

		$this->audit->record(
			summary: sprintf('Created Brand Portal "%s" (%s)', $portal->getTitle(), $portal->getSlug()),
			action: 'brand_portal_save',
			objectType: 'brand_portal',
			objectId: $portal->getId(),
			siteId: $siteId,
		);

		return $this->privateJson($portal->toAdminArray(), Response::HTTP_CREATED);
	}

	#[Route('/portals/{id}', name: 'api_admin_brand_portal_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
	public function updatePortal(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$portal = $this->entityManager->getRepository(BrandPortal::class)->find($id);
		if (!$portal instanceof BrandPortal || $portal->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Brand Portal not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$validationError = $this->applyPortalData($portal, $data, $siteId);
		if (null !== $validationError) {
			return $validationError;
		}
		$this->entityManager->flush();

		$this->audit->record(
			summary: sprintf('Updated Brand Portal #%d (%s)', $id, $portal->getSlug()),
			action: 'brand_portal_save',
			objectType: 'brand_portal',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->privateJson($portal->toAdminArray());
	}

	#[Route('/portals/{id}', name: 'api_admin_brand_portal_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function deletePortal(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$portal = $this->entityManager->getRepository(BrandPortal::class)->find($id);
		if (!$portal instanceof BrandPortal || $portal->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Brand Portal not found.'], Response::HTTP_NOT_FOUND);
		}

		$slug = $portal->getSlug();
		$this->entityManager->remove($portal);
		$this->entityManager->flush();

		$this->audit->record(
			summary: sprintf('Deleted Brand Portal #%d (%s)', $id, $slug),
			action: 'brand_portal_delete',
			objectType: 'brand_portal',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->privateJson(['deleted' => true]);
	}

	#[Route('/share-links', name: 'api_admin_brand_share_links_list', methods: ['GET'])]
	public function listShareLinks(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		/** @var list<BrandShareLink> $links */
		$links = $this->entityManager->getRepository(BrandShareLink::class)->findBy(
			['siteId' => (int) $site->getId()],
			['createdAt' => 'DESC'],
			200,
		);

		return $this->privateJson([
			'items' => array_map(static fn (BrandShareLink $l): array => $l->toAdminArray(), $links),
		]);
	}

	#[Route('/share-links', name: 'api_admin_brand_share_links_create', methods: ['POST'])]
	public function createShareLink(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$collectionId = (int) ($data['collectionId'] ?? 0);
		$label = is_string($data['label'] ?? null) ? trim($data['label']) : '';
		if ($collectionId <= 0 || '' === $label) {
			return $this->privateJson(['error' => 'collectionId and label are required.'], Response::HTTP_BAD_REQUEST);
		}

		if (!$this->collectionBelongsToSite($collectionId, $siteId)) {
			return $this->privateJson(['error' => 'Collection not found for this site.'], Response::HTTP_NOT_FOUND);
		}

		$portalId = null;
		if (isset($data['portalId']) && is_numeric($data['portalId'])) {
			$candidatePortalId = (int) $data['portalId'];
			$portal = $this->entityManager->getRepository(BrandPortal::class)->find($candidatePortalId);
			if (!$portal instanceof BrandPortal || $portal->getSiteId() !== $siteId) {
				return $this->privateJson(['error' => 'Brand Portal not found for this site.'], Response::HTTP_NOT_FOUND);
			}
			$portalId = $candidatePortalId;
		}

		$expiresInDays = max(1, min(365, (int) ($data['expiresInDays'] ?? 14)));
		$expiresAt = new \DateTimeImmutable()->modify(sprintf('+%d days', $expiresInDays));
		$rawToken = ShareLinkAccessService::generateToken();
		$tokenHash = ShareLinkAccessService::hashToken($rawToken);
		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		$link = new BrandShareLink($siteId, $collectionId, $label, $tokenHash, substr($rawToken, 0, 8), $expiresAt, $userId);
		if (null !== $portalId) {
			$link->setPortalId($portalId);
		}
		if (is_string($data['passcode'] ?? null) && '' !== $data['passcode']) {
			$link->setPasscodeHash(ShareLinkAccessService::hashPasscode($data['passcode']));
		}
		if (isset($data['maxViews']) && is_numeric($data['maxViews'])) {
			$link->setMaxViews(max(1, (int) $data['maxViews']));
		}
		if (isset($data['maxDownloads']) && is_numeric($data['maxDownloads'])) {
			$link->setMaxDownloads(max(1, (int) $data['maxDownloads']));
		}
		$link->setWatermarkEnabled((bool) ($data['watermarkEnabled'] ?? false));
		if (is_array($data['watermarkConfig'] ?? null)) {
			$link->setWatermarkConfig($data['watermarkConfig']);
		}
		$link->setAllowDownloads((bool) ($data['allowDownloads'] ?? true));
		$link->setRequireDownloadApproval((bool) ($data['requireDownloadApproval'] ?? false));
		if (is_array($data['allowedPresetKeys'] ?? null)) {
			$keys = array_values(array_filter($data['allowedPresetKeys'], static fn (mixed $v): bool => is_string($v) && 1 === preg_match('/^[a-z0-9_-]{1,64}$/', $v)));
			$link->setAllowedPresetKeys($keys);
		}

		$this->entityManager->persist($link);
		$this->entityManager->flush();

		$this->audit->record(
			summary: sprintf('Created Brand Share Link "%s" (prefix %s) for collection #%d', $label, $link->getTokenPrefix(), $collectionId),
			action: 'brand_share_create',
			objectType: 'brand_portal_share_link',
			objectId: $link->getId(),
			siteId: $siteId,
		);

		$payload = $link->toAdminArray();
		// Returned ONCE on creation; only the SHA-256 hash is stored.
		$payload['rawToken'] = $rawToken;
		$payload['shareUrl'] = '/share/'.urlencode($rawToken);

		return $this->privateJson($payload, Response::HTTP_CREATED);
	}

	#[Route('/share-links/{id}', name: 'api_admin_brand_share_links_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
	public function updateShareLink(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$link = $this->entityManager->getRepository(BrandShareLink::class)->find($id);
		if (!$link instanceof BrandShareLink || $link->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Share link not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if (is_string($data['label'] ?? null) && '' !== trim($data['label'])) {
			$link->setLabel($data['label']);
		}
		if (isset($data['expiresInDays']) && is_numeric($data['expiresInDays'])) {
			$days = max(1, min(365, (int) $data['expiresInDays']));
			$link->setExpiresAt(new \DateTimeImmutable()->modify(sprintf('+%d days', $days)));
		}
		if (true === ($data['clearPasscode'] ?? false)) {
			$link->setPasscodeHash(null);
		} elseif (is_string($data['passcode'] ?? null) && '' !== $data['passcode']) {
			$link->setPasscodeHash(ShareLinkAccessService::hashPasscode($data['passcode']));
		}
		if (array_key_exists('maxViews', $data)) {
			$link->setMaxViews(is_numeric($data['maxViews']) ? max(1, (int) $data['maxViews']) : null);
		}
		if (array_key_exists('maxDownloads', $data)) {
			$link->setMaxDownloads(is_numeric($data['maxDownloads']) ? max(1, (int) $data['maxDownloads']) : null);
		}
		if (array_key_exists('watermarkEnabled', $data)) {
			$link->setWatermarkEnabled((bool) $data['watermarkEnabled']);
		}
		if (is_array($data['watermarkConfig'] ?? null)) {
			$link->setWatermarkConfig($data['watermarkConfig']);
		}
		if (array_key_exists('allowDownloads', $data)) {
			$link->setAllowDownloads((bool) $data['allowDownloads']);
		}
		if (array_key_exists('requireDownloadApproval', $data)) {
			$link->setRequireDownloadApproval((bool) $data['requireDownloadApproval']);
		}

		$this->entityManager->flush();

		return $this->privateJson($link->toAdminArray());
	}

	#[Route('/share-links/{id}/revoke', name: 'api_admin_brand_share_links_revoke', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function revokeShareLink(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$link = $this->entityManager->getRepository(BrandShareLink::class)->find($id);
		if (!$link instanceof BrandShareLink || $link->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Share link not found.'], Response::HTTP_NOT_FOUND);
		}

		$link->revoke();
		$this->entityManager->flush();

		$this->audit->record(
			summary: sprintf('Revoked Brand Share Link #%d (prefix %s)', $id, $link->getTokenPrefix()),
			action: 'brand_share_revoke',
			objectType: 'brand_portal_share_link',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->privateJson($link->toAdminArray());
	}

	#[Route('/share-links/{id}/feedback', name: 'api_admin_brand_share_links_feedback', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function listFeedback(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$link = $this->entityManager->getRepository(BrandShareLink::class)->find($id);
		if (!$link instanceof BrandShareLink || $link->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Share link not found.'], Response::HTTP_NOT_FOUND);
		}

		/** @var list<BrandReviewFeedback> $items */
		$items = $this->entityManager->getRepository(BrandReviewFeedback::class)->findBy(
			['shareLinkId' => $id, 'siteId' => $siteId],
			['createdAt' => 'DESC'],
			200,
		);

		return $this->privateJson([
			'items' => array_map(static fn (BrandReviewFeedback $f): array => $f->toArray(), $items),
		]);
	}

	#[Route('/download-requests', name: 'api_admin_brand_download_requests_list', methods: ['GET'])]
	public function listDownloadRequests(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$criteria = ['siteId' => (int) $site->getId()];
		$status = $request->query->getString('status', '');
		if ('' !== $status && 'all' !== $status) {
			$criteria['status'] = $status;
		}

		/** @var list<BrandDownloadRequest> $items */
		$items = $this->entityManager->getRepository(BrandDownloadRequest::class)->findBy(
			$criteria,
			['createdAt' => 'DESC'],
			200,
		);

		return $this->privateJson([
			'items' => array_map(static fn (BrandDownloadRequest $r): array => $r->toAdminArray(), $items),
		]);
	}

	#[Route('/download-requests/{id}/approve', name: 'api_admin_brand_download_requests_approve', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function approveDownloadRequest(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$req = $this->entityManager->getRepository(BrandDownloadRequest::class)->find($id);
		if (!$req instanceof BrandDownloadRequest || $req->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Download request not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		$ttlHours = is_array($data) ? (int) ($data['ttlHours'] ?? 72) : 72;
		$maxDownloads = is_array($data) ? (int) ($data['maxDownloads'] ?? 3) : 3;
		$notes = is_array($data) && is_string($data['notes'] ?? null) ? trim($data['notes']) : null;
		$user = $this->getUser();
		$reviewerId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		$baseUrl = $this->resolveSiteBaseUrl($site, $request);

		try {
			$result = $this->downloadWorkflow->approve(
				$req,
				$reviewerId,
				$baseUrl,
				$ttlHours,
				$maxDownloads,
				$notes,
			);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->privateJson($result['request']->toAdminArray());
	}

	#[Route('/download-requests/{id}/reject', name: 'api_admin_brand_download_requests_reject', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function rejectDownloadRequest(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$req = $this->entityManager->getRepository(BrandDownloadRequest::class)->find($id);
		if (!$req instanceof BrandDownloadRequest || $req->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Download request not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		$notes = is_array($data) && is_string($data['notes'] ?? null) ? trim($data['notes']) : null;
		$user = $this->getUser();
		$reviewerId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		try {
			$updated = $this->downloadWorkflow->reject($req, $reviewerId, $notes);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->privateJson($updated->toAdminArray());
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyPortalData(BrandPortal $portal, array $data, int $siteId): ?JsonResponse
	{
		if (is_string($data['title'] ?? null) && '' !== trim($data['title'])) {
			$portal->setTitle($data['title']);
		}
		if (array_key_exists('description', $data)) {
			$portal->setDescription(is_string($data['description']) ? $data['description'] : null);
		}
		if (array_key_exists('enabled', $data)) {
			$portal->setEnabled((bool) $data['enabled']);
		}
		if (is_string($data['accessMode'] ?? null)) {
			$portal->setAccessMode($data['accessMode']);
		}
		if (true === ($data['clearPasscode'] ?? false)) {
			$portal->setPasscodeHash(null);
			$portal->setAccessMode(BrandPortal::ACCESS_PUBLIC);
		} elseif (is_string($data['passcode'] ?? null) && '' !== $data['passcode']) {
			$portal->setPasscodeHash(ShareLinkAccessService::hashPasscode($data['passcode']));
		}
		if (array_key_exists('syncDesignTokens', $data)) {
			$portal->setSyncDesignTokens((bool) $data['syncDesignTokens']);
		}
		if (array_key_exists('manualTokensOverride', $data) && (is_array($data['manualTokensOverride']) || null === $data['manualTokensOverride'])) {
			$portal->setManualTokensOverride($data['manualTokensOverride']);
		}
		if (is_array($data['logoAssets'] ?? null)) {
			$logos = [];
			foreach ($data['logoAssets'] as $row) {
				if (!is_array($row) || !isset($row['assetId'], $row['label']) || !is_numeric($row['assetId']) || !is_string($row['label'])) {
					continue;
				}
				$assetId = (int) $row['assetId'];
				if (!$this->assetBelongsToSite($assetId, $siteId)) {
					return $this->privateJson(['error' => sprintf('Logo asset #%d does not belong to this site.', $assetId)], Response::HTTP_BAD_REQUEST);
				}
				$entry = [
					'assetId' => $assetId,
					'label' => mb_substr(trim($row['label']), 0, 120),
				];
				if (is_string($row['usageNote'] ?? null)) {
					$entry['usageNote'] = mb_substr(trim($row['usageNote']), 0, 500);
				}
				if (is_string($row['backgroundHint'] ?? null) && in_array($row['backgroundHint'], ['light', 'dark', 'any'], true)) {
					$entry['backgroundHint'] = $row['backgroundHint'];
				}
				$logos[] = $entry;
			}
			$portal->setLogoAssets($logos);
		}
		if (is_array($data['featuredCollectionIds'] ?? null)) {
			$colIds = [];
			foreach ($data['featuredCollectionIds'] as $rawId) {
				if (!is_numeric($rawId)) {
					continue;
				}
				$colId = (int) $rawId;
				if (!$this->collectionBelongsToSite($colId, $siteId)) {
					return $this->privateJson(['error' => sprintf('Collection #%d does not belong to this site.', $colId)], Response::HTTP_BAD_REQUEST);
				}
				$colIds[] = $colId;
			}
			$portal->setFeaturedCollectionIds($colIds);
		}
		if (array_key_exists('guidelinesMarkdown', $data)) {
			$portal->setGuidelinesMarkdown(is_string($data['guidelinesMarkdown']) ? $data['guidelinesMarkdown'] : null);
		}
		if (is_array($data['presetSizes'] ?? null)) {
			$presets = [];
			foreach ($data['presetSizes'] as $row) {
				if (!is_array($row) || !is_string($row['key'] ?? null) || !is_string($row['label'] ?? null)) {
					continue;
				}
				$key = strtolower(trim($row['key']));
				$format = is_string($row['format'] ?? null) ? strtolower(trim($row['format'])) : 'png';
				if (1 !== preg_match('/^[a-z0-9_-]{1,64}$/', $key) || !in_array($format, self::ALLOWED_PRESET_FORMATS, true)) {
					return $this->privateJson(['error' => sprintf('Invalid preset configuration for "%s".', $key)], Response::HTTP_BAD_REQUEST);
				}
				$presets[] = [
					'key' => $key,
					'label' => mb_substr(trim($row['label']), 0, 80),
					'maxWidth' => max(64, min(4096, (int) ($row['maxWidth'] ?? 1200))),
					'maxHeight' => max(64, min(4096, (int) ($row['maxHeight'] ?? 1200))),
					'format' => $format,
					'quality' => max(40, min(100, (int) ($row['quality'] ?? 90))),
				];
			}
			$portal->setPresetSizes($presets);
		}
		if (array_key_exists('requireDownloadApproval', $data)) {
			$portal->setRequireDownloadApproval((bool) $data['requireDownloadApproval']);
		}
		if (array_key_exists('watermarkPreviews', $data)) {
			$portal->setWatermarkPreviews((bool) $data['watermarkPreviews']);
		}
		if (is_array($data['watermarkConfig'] ?? null)) {
			$portal->setWatermarkConfig($data['watermarkConfig']);
		}

		return null;
	}

	private function collectionBelongsToSite(int $collectionId, int $siteId): bool
	{
		$col = $this->entityManager->find(DigitalAssetCollection::class, $collectionId);
		if (!$col instanceof DigitalAssetCollection) {
			return false;
		}
		$colSiteId = (int) $col->getSiteId();

		return 0 === $colSiteId || $colSiteId === $siteId;
	}

	private function assetBelongsToSite(int $assetId, int $siteId): bool
	{
		$asset = $this->entityManager->find(AbstractDigitalAsset::class, $assetId);
		if (!$asset instanceof AbstractDigitalAsset) {
			return false;
		}
		$assetSiteId = (int) $asset->getSiteId();

		return 0 === $assetSiteId || $assetSiteId === $siteId;
	}

	private function resolveSiteBaseUrl(Site $site, Request $request): string
	{
		$rawDomain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		if (is_string($rawDomain) && '' !== trim($rawDomain)) {
			$domain = trim($rawDomain);
			if (str_starts_with($domain, 'http://') || str_starts_with($domain, 'https://')) {
				return rtrim($domain, '/');
			}

			return 'https://'.rtrim($domain, '/');
		}

		return $request->getSchemeAndHttpHost();
	}

	/**
	 * @return array{0: ?Site, 1: ?JsonResponse}
	 */
	private function resolveAuthorizedSite(Request $request): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, $this->privateJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED)];
		}

		$site = null;
		$siteIdParam = $request->query->get('siteId');
		if (null !== $siteIdParam && '' !== $siteIdParam) {
			$validated = filter_var($siteIdParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (false === $validated) {
				return [null, $this->privateJson(['error' => 'Invalid siteId.'], Response::HTTP_BAD_REQUEST)];
			}
			$found = $this->sites->find($validated, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($found instanceof Site) {
				$site = $found;
			}
		} elseif (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
		}

		if (!$site instanceof Site) {
			return [null, $this->privateJson(['error' => 'Site not found.'], Response::HTTP_NOT_FOUND)];
		}
		if (!$this->siteAccessPolicy->canManageSite($user, $site, self::EDITOR_ROLES)) {
			return [null, $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN)];
		}
		if (!$this->activationChecker->isActiveForSite('iikiti-brand-portal', $site)) {
			return [null, $this->privateJson(['error' => 'Brand Portal plugin is not active for this site.'], Response::HTTP_NOT_FOUND)];
		}

		return [$site, null];
	}

	private function privateJson(mixed $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, [
			'Cache-Control' => 'private, no-store, max-age=0',
			'CDN-Cache-Control' => 'no-store',
		]);
	}
}
