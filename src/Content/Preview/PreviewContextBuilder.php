<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Web\Template\TemplateResolutionContext;
use iikiti\CMS\Web\Template\TemplateResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves read-only snapshot overlays for a verified {@see ContentPreviewLink}
 * without mutating any Doctrine-managed DbObject entities.
 */
final readonly class PreviewContextBuilder
{
	public function __construct(
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentPublishingStateRepository $states,
		private TemplateResolver $templateResolver,
		private ?ContentRevisionRepository $revisions = null,
	) {
	}

	public function build(ContentPreviewLink $link, Site $site): PreviewRenderContext
	{
		$subject = $this->subjectResolver->resolve($link->getObjectType().':'.$link->getObjectId());
		if (!$subject instanceof ContentWorkflowSubject) {
			throw new NotFoundHttpException('Preview target not found.');
		}

		$mode = $link->getMode();
		$previewAt = 'scheduled' === $mode ? $link->getPreviewAt() : null;
		$templateSnapshot = null;
		$objectSnapshot = null;
		$homeSnapshot = null;
		$statusNotice = null;

		if ('draft' === $mode) {
			$snap = $this->draftSnapshot($subject);
			if ('template' === $subject->objectType) {
				$templateSnapshot = $snap;
			} elseif ('site_home' === $subject->objectType) {
				$homeSnapshot = $snap;
			} else {
				$objectSnapshot = $snap;
			}
		} elseif ('revision' === $mode && null !== $link->getRevisionNumber()) {
			$snap = $this->revisionSnapshot($subject, $link->getRevisionNumber());
			if ('template' === $subject->objectType) {
				$templateSnapshot = $snap;
			} elseif ('site_home' === $subject->objectType) {
				$homeSnapshot = $snap;
			} else {
				$objectSnapshot = $snap;
			}
		} elseif ('scheduled' === $mode && null !== $previewAt) {
			$state = $this->states->findByObjectId($subject->objectId);
			$targetSnap = $this->scheduledSnapshotAt($subject->object, $subject->objectType, $state, $previewAt);

			if ('template' === $subject->objectType) {
				$templateSnapshot = $targetSnap;
			} elseif ('site_home' === $subject->objectType) {
				$homeSnapshot = $targetSnap;
			} else {
				$objectSnapshot = $targetSnap;
				if (!$this->isLiveAt($subject->object, $state, $previewAt)) {
					$statusNotice = sprintf('Not live at %s (scheduled preview)', $previewAt->format('Y-m-d H:i T'));
				}
			}

			// Also overlay scheduled template and site_home snapshots when rendering a page/object.
			if (!in_array($subject->objectType, ['template', 'site_home'], true)) {
				$resolvedTemplate = $this->templateResolver->resolve(new TemplateResolutionContext(
					site: $site,
					object: $subject->object,
					objectType: $subject->object::class,
					home: false,
				));
				if ($resolvedTemplate instanceof Template && null !== $resolvedTemplate->getId()) {
					$tplState = $this->states->findByObjectId((int) $resolvedTemplate->getId());
					$templateSnapshot = $this->scheduledSnapshotAt($resolvedTemplate, 'template', $tplState, $previewAt);
				}
			}
			if ('site_home' !== $subject->objectType && null !== $site->getId()) {
				$homeState = $this->states->findByObjectId((int) $site->getId());
				$homeSnapshot = $this->scheduledSnapshotAt($site, 'site_home', $homeState, $previewAt);
			}
		}

		return PreviewRenderContext::fromSnapshots(
			link: $link,
			objectType: $subject->objectType,
			objectId: $subject->objectId,
			targetObject: $subject->object,
			site: $site,
			previewAt: $previewAt,
			templateSnapshot: $templateSnapshot,
			objectSnapshot: $objectSnapshot,
			homeSnapshot: $homeSnapshot,
			statusNotice: $statusNotice,
		);
	}

	private function draftSnapshot(ContentWorkflowSubject $subject): ?RevisionSnapshot
	{
		if (null === $subject->revisionTarget) {
			return null;
		}

		return $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
	}

	private function revisionSnapshot(ContentWorkflowSubject $subject, int $revisionNumber): RevisionSnapshot
	{
		if (null === $subject->revisionTarget || null === $this->revisions) {
			throw new NotFoundHttpException('Revisions are not supported for this content type.');
		}
		$rev = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $revisionNumber);
		if (!$rev instanceof ContentRevision) {
			throw new NotFoundHttpException('Preview revision not found.');
		}

		return $rev->getSnapshot();
	}

	private function scheduledSnapshotAt(DbObject $object, string $objectType, ?ContentPublishingState $state, \DateTimeImmutable $at): ?RevisionSnapshot
	{
		if (null === $state || null === $state->getPublishAt() || $state->getPublishAt() > $at) {
			return null;
		}
		$revNumber = $state->getScheduledRevisionNumber() ?? $state->getReviewRevisionNumber();
		if (null === $revNumber || null === $this->revisions) {
			return null;
		}
		$revType = match ($objectType) {
			'template' => 'template',
			'reusableblock', 'reusable_block' => 'reusable_block',
			'site_home' => 'site_home',
			default => 'object',
		};
		$rev = $this->revisions->findOneByNumber($object->getSiteId(), $revType, (int) $object->getId(), $revNumber);

		return $rev?->getSnapshot();
	}

	private function isLiveAt(DbObject $object, ?ContentPublishingState $state, \DateTimeImmutable $at): bool
	{
		$unpublishAt = $state?->getUnpublishAt() ?? $object->getUnpublishAt();
		if (null !== $unpublishAt && $unpublishAt <= $at) {
			return false;
		}
		if (true === ($state?->isLive() ?? $object->isPublished())) {
			return true;
		}
		$publishAt = $state?->getPublishAt() ?? $object->getPublishAt();

		return null !== $publishAt && $publishAt <= $at;
	}
}
