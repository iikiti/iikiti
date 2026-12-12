<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

final readonly class ArchiveStaleContentAction implements WorkflowTransitionActionInterface
{
	public const KEY = 'content_health.archive_stale';

	/**
	 * @param (\Closure(): ContentPublishingManager)|null $publishingManagerProvider
	 */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $audit,
		#[AutowireServiceClosure(ContentPublishingManager::class)]
		private ?\Closure $publishingManagerProvider = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function execute(WorkflowActionContext $context): void
	{
		$site = $context->instance->getSite();
		$siteId = null !== $site && null !== $site->getId() ? (int) $site->getId() : 0;
		$objectType = strtolower($context->instance->getSubjectType() ?? 'page');
		$objectId = (int) ($context->instance->getSubjectId() ?? 0);
		if ($siteId <= 0 || $objectId <= 0) {
			return;
		}

		if (null !== $this->publishingManagerProvider && null !== $context->actor) {
			try {
				$manager = ($this->publishingManagerProvider)();
				$manager->applyTransition($objectType, $objectId, 'archive', [], $context->actor);
			} catch (\Throwable) {
				// Subject may already be archived or lack an archive transition
			}
		}

		$state = $this->entityManager->getRepository(ContentHealthReviewState::class)->findOneBy([
			'siteId' => $siteId,
			'objectType' => $objectType,
			'objectId' => $objectId,
		]);
		if ($state instanceof ContentHealthReviewState) {
			$state->setLastReviewedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->
				setLastReviewedBy(null !== $context->actor && null !== $context->actor->getId() ? (int) $context->actor->getId() : null)->
				setLastReviewOutcome('archived')->
				setActiveWorkflowInstanceId(null)->
				setNextReviewDueAt(null);
		}

		$this->audit->record(
			action: 'health_review_complete',
			summary: sprintf('Archived stale %s #%d via content health review', $objectType, $objectId),
			objectType: $objectType,
			objectId: $objectId,
			details: ['outcome' => 'archived'],
			siteId: $siteId,
		);
	}
}
