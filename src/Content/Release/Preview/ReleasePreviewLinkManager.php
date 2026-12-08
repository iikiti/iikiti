<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Preview;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Content\ContentReleasePreviewLinkRepository;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ReleasePreviewLinkManager
{
	private const DEFAULT_TTL_SECONDS = 86400;
	private const MAX_TTL_SECONDS = 2592000; // 30 days

	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentReleaseRepository $releases,
		private ContentReleasePreviewLinkRepository $links,
		private ReleasePreviewSigner $signer,
		private PermissionChecker $permissionChecker,
		private WorkflowAccessPolicy $accessPolicy,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function listLinks(int $releaseId, Site $site, User $actor): array
	{
		$this->assertCanManagePreviews($actor, $site);
		$release = $this->releases->findByIdForSite($releaseId, (int) $site->getId());
		if (null === $release) {
			throw new NotFoundHttpException('Content release not found.');
		}

		return array_map(fn (ContentReleasePreviewLink $l): array => $this->serializeLink($l, includeSignedUrl: false), $this->links->findForRelease($releaseId));
	}

	/** @return array<string, mixed> */
	public function createLink(
		int $releaseId,
		Site $site,
		User $actor,
		string $label = '',
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
		?int $maxViews = null,
		string $entryPath = '/',
	): array {
		$this->assertCanManagePreviews($actor, $site);
		$release = $this->releases->findByIdForSite($releaseId, (int) $site->getId());
		if (null === $release) {
			throw new NotFoundHttpException('Content release not found.');
		}
		if (!$release->isPreviewable()) {
			throw new ConflictHttpException('Preview links can only be created for active (draft, in_review, approved, scheduled) releases.');
		}
		if ($ttlSeconds < 60 || $ttlSeconds > self::MAX_TTL_SECONDS) {
			throw new BadRequestHttpException('TTL must be between 60 seconds and 30 days.');
		}
		if (null !== $maxViews && $maxViews < 1) {
			throw new BadRequestHttpException('maxViews must be at least 1.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', $ttlSeconds));
		$tokenId = bin2hex(random_bytes(16));
		$stateSalt = bin2hex(random_bytes(16));
		$safeEntryPath = $this->signer->sanitizeRelativePath($entryPath, '/');

		$link = new ContentReleasePreviewLink(
			tokenId: $tokenId,
			releaseId: $releaseId,
			siteId: (int) $site->getId(),
			expiresAt: $expiresAt,
			stateSalt: $stateSalt,
			label: $label,
			entryPath: $safeEntryPath,
			createdByUserId: $actor->getId(),
			maxViews: $maxViews,
		);

		$this->entityManager->persist($link);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created site-wide preview link for release #%d "%s"', $releaseId, $release->getName()),
			action: 'release_preview_created',
			objectType: 'ContentRelease',
			objectId: $releaseId,
			details: ['label' => $link->getLabel(), 'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM), 'maxViews' => $maxViews],
			siteId: (int) $site->getId(),
		);

		return $this->serializeLink($link);
	}

	public function revokeLink(string $tokenId, Site $site, User $actor): void
	{
		$this->assertCanManagePreviews($actor, $site);
		$link = $this->links->findByTokenId($tokenId);
		if (!$link instanceof ContentReleasePreviewLink || $link->getSiteId() !== (int) $site->getId()) {
			throw new NotFoundHttpException('Release preview link not found.');
		}
		$link->revoke($actor->getId());
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Revoked site-wide preview link for release #%d', $link->getReleaseId()),
			action: 'release_preview_revoked',
			objectType: 'ContentRelease',
			objectId: $link->getReleaseId(),
			details: ['label' => $link->getLabel()],
			siteId: (int) $site->getId(),
		);
	}

	/** @return array<string, mixed> */
	public function serializeLink(ContentReleasePreviewLink $link, bool $includeSignedUrl = true): array
	{
		$data = [
			'tokenId' => $link->getTokenId(),
			'releaseId' => $link->getReleaseId(),
			'label' => $link->getLabel(),
			'entryPath' => $link->getEntryPath(),
			'expiresAt' => $link->getExpiresAt()->format(\DateTimeInterface::ATOM),
			'revokedAt' => $link->getRevokedAt()?->format(\DateTimeInterface::ATOM),
			'maxViews' => $link->getMaxViews(),
			'accessCount' => $link->getAccessCount(),
			'createdAt' => $link->getCreatedAt()->format(\DateTimeInterface::ATOM),
		];

		if ($includeSignedUrl && !$link->isRevoked() && $link->getExpiresAt() > new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
			$params = $this->signer->signUrlParams($link);
			$query = http_build_query([
				'_expiration' => $params['_expiration'],
				'_hash' => $params['_hash'],
				'path' => $link->getEntryPath(),
			]);
			$data['url'] = sprintf('/_release-preview/%s?%s', $link->getTokenId(), $query);
		}

		return $data;
	}

	private function assertCanManagePreviews(User $actor, Site $site): void
	{
		if ($this->accessPolicy->isGlobalAdmin($actor) || $this->accessPolicy->canManageSite($actor, $site) || $this->permissionChecker->canAccess($actor, 'Page', 'write')) {
			return;
		}
		throw new AccessDeniedHttpException('You do not have permission to manage release preview links for this site.');
	}
}
