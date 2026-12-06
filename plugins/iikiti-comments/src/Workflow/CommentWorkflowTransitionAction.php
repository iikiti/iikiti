<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Outbound\CommentIntegrationDispatcher;
use iikiti\Extension\Comments\Outbound\CommentNotificationDispatcher;
use iikiti\Extension\Comments\Outbound\CommentWebhookDispatcher;

final readonly class CommentWorkflowTransitionAction implements WorkflowTransitionActionInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
		private ?CommentNotificationDispatcher $notificationDispatcher = null,
		private ?CommentWebhookDispatcher $webhookDispatcher = null,
		private ?CommentIntegrationDispatcher $integrationDispatcher = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return CommentWorkflowDefinitionProvider::ACTION_SYNC_STATUS;
	}

	#[\Override]
	public function execute(WorkflowActionContext $context): void
	{
		$subject = $context->subject;
		if (!$subject instanceof Comment) {
			return;
		}

		$previousStatus = $subject->getStatus();
		$targetStatus = match ($context->transitionName) {
			'approve' => Comment::STATUS_APPROVED,
			'reject' => Comment::STATUS_REJECTED,
			'mark_spam' => Comment::STATUS_SPAM,
			default => null,
		};

		if (null === $targetStatus || $previousStatus === $targetStatus) {
			return;
		}

		$subject->setStatus($targetStatus);
		$this->entityManager->persist($subject);

		$auditAction = match ($targetStatus) {
			Comment::STATUS_APPROVED => 'comment_approved',
			Comment::STATUS_REJECTED => 'comment_rejected',
			default => 'comment_marked_spam',
		};

		$this->auditRecorder->record(
			summary: sprintf('Comment #%d transitioned from %s to %s', (int) $subject->getId(), $previousStatus, $targetStatus),
			action: $auditAction,
			objectType: 'comment',
			objectId: $subject->getId(),
			beforeState: ['status' => $previousStatus],
			afterState: ['status' => $targetStatus],
			siteId: (int) $subject->getSiteId(),
			flush: false,
		);

		$site = $context->site instanceof Site ? $context->site : $this->entityManager->find(Site::class, (int) $subject->getSiteId());
		if ($site instanceof Site) {
			$eventType = match ($targetStatus) {
				Comment::STATUS_APPROVED => 'comment.approved',
				Comment::STATUS_REJECTED => 'comment.rejected',
				default => 'comment.marked_spam',
			};
			$this->webhookDispatcher?->dispatch($site, $subject, $eventType);
			$this->notificationDispatcher?->dispatch($site, $subject, $eventType);
			if (Comment::STATUS_APPROVED === $targetStatus && null !== $subject->getParentId()) {
				$this->notificationDispatcher?->dispatch($site, $subject, 'comment.reply_created');
			}
			$this->integrationDispatcher?->dispatch($site, $subject, $eventType);
		}
	}
}
