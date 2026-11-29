<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Content\ContentPreviewLinkRepository;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PreviewLinkManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentPreviewLinkRepository $links,
		private PreviewLinkSigner $signer,
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentPublishingTypeRegistry $types,
		private WorkflowAccessPolicy $accessPolicy,
		private ?ContentRevisionRepository $revisions = null,
		private ?AuditRecorder $auditRecorder = null,
		#[Autowire('%preview_link_default_ttl_seconds%')]
		private int $defaultTtlSeconds = 259200,
		#[Autowire('%preview_link_max_ttl_seconds%')]
		private int $maxTtlSeconds = 2592000,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForTarget(string $type, int $id, User $actor, bool $includeInactive = false): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor);
		$rows = $this->links->findForObject($subject->objectId, $includeInactive);

		return array_map(fn (ContentPreviewLink $link): array => $this->serialize($link), $rows);
	}

	/** @return array<string,mixed> */
	public function create(
		string $type,
		int $id,
		User $actor,
		string $mode = 'draft',
		?int $revisionNumber = null,
		?string $previewAt = null,
		?int $ttlSeconds = null,
		string $label = '',
		?int $maxViews = null,
	): array {
		$subject = $this->resolveAndAuthorize($type, $id, $actor);
		if (!$subject->typeDefinition->supportsPreview) {
			throw new BadRequestHttpException(sprintf('Content type "%s" does not support shareable previews.', $subject->objectType));
		}

		if (!in_array($mode, ['draft', 'revision', 'scheduled'], true)) {
			throw new BadRequestHttpException('Preview mode must be draft, revision, or scheduled.');
		}

		$parsedPreviewAt = null;
		if ('revision' === $mode) {
			if (null === $revisionNumber || $revisionNumber < 1) {
				throw new BadRequestHttpException('revisionNumber is required for revision preview links.');
			}
			if (null !== $subject->revisionTarget && null !== $this->revisions) {
				$rev = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $revisionNumber);
				if (null === $rev) {
					throw new NotFoundHttpException('Revision not found.');
				}
			}
		} elseif ('scheduled' === $mode) {
			if (!is_string($previewAt) || '' === trim($previewAt)) {
				throw new BadRequestHttpException('previewAt is required for scheduled preview links.');
			}
			try {
				$parsedPreviewAt = (new \DateTimeImmutable($previewAt))->setTimezone(new \DateTimeZone('UTC'));
			} catch (\Throwable) {
				throw new BadRequestHttpException('previewAt must be a valid ISO-8601 timestamp.');
			}
		}

		$ttl = $ttlSeconds ?? $this->defaultTtlSeconds;
		if ($ttl < 60 || $ttl > $this->maxTtlSeconds) {
			throw new BadRequestHttpException(sprintf('TTL must be between 60 and %d seconds.', $this->maxTtlSeconds));
		}
		if (null !== $maxViews && ($maxViews < 1 || $maxViews > 100000)) {
			throw new BadRequestHttpException('maxViews must be between 1 and 100000.');
		}

		$siteId = $subject->getEffectiveSiteId();
		if (0 === $siteId && SiteRegistry::hasCurrent() && null !== SiteRegistry::getCurrent()->getId()) {
			$siteId = (int) SiteRegistry::getCurrent()->getId();
		}
		if ($siteId < 1) {
			throw new BadRequestHttpException('A concrete site context is required to generate a preview link.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', $ttl));
		$tokenId = bin2hex(random_bytes(16));
		$stateSalt = bin2hex(random_bytes(16));

		$link = new ContentPreviewLink(
			tokenId: $tokenId,
			siteId: $siteId,
			objectType: $subject->objectType,
			objectId: $subject->objectId,
			mode: $mode,
			expiresAt: $expiresAt,
			stateSalt: $stateSalt,
			revisionNumber: $revisionNumber,
			previewAt: $parsedPreviewAt,
			label: $label,
			createdByUserId: $actor->getId(),
			maxViews: $maxViews,
		);
		$this->entityManager->persist($link);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created %s preview link for %s #%d', $mode, $subject->objectType, $subject->objectId),
			action: 'created',
			objectType: 'ContentPreviewLink',
			objectId: $link->getId(),
			details: ['objectType' => $subject->objectType, 'objectId' => $subject->objectId, 'mode' => $mode],
		);

		return $this->serialize($link);
	}

	public function revoke(string $tokenId, User $actor): void
	{
		$link = $this->links->findByTokenId($tokenId);
		if (!$link instanceof ContentPreviewLink) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$this->resolveAndAuthorize($link->getObjectType(), $link->getObjectId(), $actor, $link->getSiteId());
		$link->revoke($actor->getId());
		$this->entityManager->flush();
	}

	public function revokeAll(string $type, int $id, User $actor): int
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor);
		$count = 0;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		foreach ($this->links->findForObject($subject->objectId, false) as $link) {
			$link->revoke($actor->getId(), $now);
			++$count;
		}
		if ($count > 0) {
			$this->entityManager->flush();
		}

		return $count;
	}

	/** @return array<string,mixed> */
	public function serialize(ContentPreviewLink $link): array
	{
		return [
			'tokenId' => $link->getTokenId(),
			'url' => $this->signer->sign($link),
			'siteId' => $link->getSiteId(),
			'objectType' => $link->getObjectType(),
			'objectId' => $link->getObjectId(),
			'mode' => $link->getMode(),
			'revisionNumber' => $link->getRevisionNumber(),
			'previewAt' => $link->getPreviewAt()?->format(\DateTimeInterface::ATOM),
			'label' => $link->getLabel(),
			'expiresAt' => $link->getExpiresAt()->format(\DateTimeInterface::ATOM),
			'revokedAt' => $link->getRevokedAt()?->format(\DateTimeInterface::ATOM),
			'maxViews' => $link->getMaxViews(),
			'accessCount' => $link->getAccessCount(),
			'lastAccessedAt' => $link->getLastAccessedAt()?->format(\DateTimeInterface::ATOM),
			'createdAt' => $link->getCreatedAt()->format(\DateTimeInterface::ATOM),
		];
	}

	private function resolveAndAuthorize(string $type, int $id, User $actor, ?int $expectedSiteId = null): ContentWorkflowSubject
	{
		$normalized = $this->types->normalizeTypeAlias($type);
		$subject = $this->subjectResolver->resolve($normalized.':'.$id);
		if (!$subject instanceof ContentWorkflowSubject) {
			throw new NotFoundHttpException('Content target not found.');
		}

		if (!$this->accessPolicy->isGlobalAdmin($actor)) {
			$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
			$targetSiteId = $expectedSiteId ?? $subject->getEffectiveSiteId();
			if (0 !== $targetSiteId && (null === $currentSite || (int) $currentSite->getId() !== $targetSiteId)) {
				throw new NotFoundHttpException('Content target not found.');
			}
		}

		if (!$this->subjectResolver->authorizeActor($actor, $subject, 'write')) {
			throw new AccessDeniedHttpException('You do not have permission to manage preview links for this content.');
		}

		return $subject;
	}
}
