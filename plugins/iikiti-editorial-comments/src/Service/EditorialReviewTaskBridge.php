<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Workflow\Task\WorkflowTaskSynchronizer;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentMention;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentThread;

final readonly class EditorialReviewTaskBridge
{
	public const string PARENT_PLACE = 'in_review';
	public const string TASK_PLACE = 'editorial_review_mention';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private WorkflowTaskSynchronizer $taskSynchronizer,
		private EditorialCommentsSettings $settings,
		private ?UserRepository $users = null,
	) {
	}

	/**
	 * @param list<EditorialCommentMention> $mentions
	 */
	public function syncMentionsForThread(
		EditorialCommentThread $thread,
		array $mentions,
		User $actor,
		Site $site,
	): void {
		if ([] === $mentions || !$this->settings->forSite($site)['sync_review_tasks']) {
			return;
		}
		if (!$thread->isOpen()) {
			return;
		}

		$instance = $this->findActiveReviewInstance($thread->getSiteId(), $thread->getContextId());
		if (!$instance instanceof WorkflowInstance) {
			return;
		}

		$threadId = $thread->getId();
		if (null === $threadId) {
			return;
		}
		if ($thread->getWorkflowInstanceId() !== $instance->getId()) {
			$thread->setWorkflowInstanceId((int) $instance->getId());
		}

		$actorId = (int) ($actor->getId() ?? 0);
		$label = $this->buildTaskLabel($thread);
		$userIds = array_values(array_unique(array_filter(
			array_map(static fn (EditorialCommentMention $m): int => $m->getMentionedUserId(), $mentions),
			static fn (int $id): bool => $id > 0 && $id !== $actorId,
		)));
		$usersById = $this->loadUsersById($userIds);

		foreach ($mentions as $mention) {
			if ($mention->getComment()->isDeleted()) {
				continue;
			}
			$mentionedUserId = $mention->getMentionedUserId();
			if ($mentionedUserId <= 0 || $mentionedUserId === $actorId) {
				continue;
			}
			$user = $usersById[$mentionedUserId] ?? null;
			if (!$user instanceof User || !$user->isActive()) {
				continue;
			}
			$sourceKey = sprintf('editorial_thread:%d:user:%d', $threadId, $mentionedUserId);
			try {
				$task = $this->taskSynchronizer->syncSupplementalTask(
					$instance,
					self::PARENT_PLACE,
					self::TASK_PLACE,
					$sourceKey,
					$user,
					$label,
				);
				$mention->setWorkflowTaskId(null !== $task->getId() ? (int) $task->getId() : null);
			} catch (\LogicException|\InvalidArgumentException) {
				// Instance may have left `in_review` concurrently or user lost site access.
			}
		}
	}

	public function completeTasksForThread(EditorialCommentThread $thread): int
	{
		$threadId = $thread->getId();
		$instanceId = $thread->getWorkflowInstanceId();
		if (null === $threadId || null === $instanceId) {
			return 0;
		}
		$instance = $this->entityManager->find(WorkflowInstance::class, $instanceId);
		if (!$instance instanceof WorkflowInstance) {
			return 0;
		}

		return $this->taskSynchronizer->completeSupplementalTasksByPrefix(
			$instance,
			sprintf('editorial_thread:%d:', $threadId),
		);
	}

	public function syncOpenThreadsOnSubmitForReview(int $objectId, int $siteId, WorkflowInstance $instance): void
	{
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site || !$this->settings->forSite($site)['sync_review_tasks']) {
			return;
		}
		if ('active' !== $instance->getExecutionState() || ($instance->getMarking()[self::PARENT_PLACE] ?? 0) <= 0) {
			return;
		}

		// `contextId` is globally unique via `object_identity(id)`, so querying by
		// `(siteId, contextId, status)` covers Pages, Templates, and ReusableBlocks alike.
		$threads = $this->entityManager->getRepository(EditorialCommentThread::class)->findBy([
			'siteId' => $siteId,
			'contextId' => $objectId,
			'status' => EditorialCommentThread::STATUS_OPEN,
		]);
		if ([] === $threads) {
			return;
		}

		$instanceId = (int) ($instance->getId() ?? 0);
		$mentions = $this->entityManager->getRepository(EditorialCommentMention::class)->findBy([
			'thread' => $threads,
		]);
		$mentionsByThreadId = [];
		$userIds = [];
		foreach ($mentions as $mention) {
			$tid = $mention->getThread()->getId();
			if (null === $tid) {
				continue;
			}
			$mentionsByThreadId[$tid][] = $mention;
			$uid = $mention->getMentionedUserId();
			if ($uid > 0) {
				$userIds[$uid] = $uid;
			}
		}
		$usersById = $this->loadUsersById(array_values($userIds));

		foreach ($threads as $thread) {
			$thread->setWorkflowInstanceId($instanceId > 0 ? $instanceId : null);
			$threadId = $thread->getId();
			if (null === $threadId) {
				continue;
			}
			$label = $this->buildTaskLabel($thread);
			foreach ($mentionsByThreadId[$threadId] ?? [] as $mention) {
				$comment = $mention->getComment();
				if ($comment->isDeleted()) {
					continue;
				}
				$mentionedUserId = $mention->getMentionedUserId();
				if ($mentionedUserId === $comment->getAuthorUserId()) {
					continue;
				}
				$user = $usersById[$mentionedUserId] ?? null;
				if (!$user instanceof User || !$user->isActive()) {
					continue;
				}
				$sourceKey = sprintf('editorial_thread:%d:user:%d', $threadId, $mentionedUserId);
				try {
					$task = $this->taskSynchronizer->syncSupplementalTask(
						$instance,
						self::PARENT_PLACE,
						self::TASK_PLACE,
						$sourceKey,
						$user,
						$label,
					);
					$mention->setWorkflowTaskId(null !== $task->getId() ? (int) $task->getId() : null);
				} catch (\LogicException|\InvalidArgumentException) {
					// Skip invalid/inactive users without failing submit_for_review.
				}
			}
		}
		$this->entityManager->flush();
	}

	/**
	 * @param list<int> $userIds
	 *
	 * @return array<int, User>
	 */
	private function loadUsersById(array $userIds): array
	{
		if ([] === $userIds) {
			return [];
		}
		$repo = $this->users ?? $this->entityManager->getRepository(User::class);
		$found = null !== $this->users ?
			$this->users->findBy(['id' => $userIds], null, null, null, ['filterBySite' => false]) :
			$repo->findBy(['id' => $userIds]);
		$byId = [];
		foreach ($found as $user) {
			$uid = $user->getId();
			if (null !== $uid) {
				$byId[(int) $uid] = $user;
			}
		}

		return $byId;
	}

	private function findActiveReviewInstance(int $siteId, int $objectId): ?WorkflowInstance
	{
		$state = $this->entityManager->getRepository(ContentPublishingState::class)->findOneBy([
			'siteId' => $siteId,
			'objectId' => $objectId,
		]);
		if (!$state instanceof ContentPublishingState || self::PARENT_PLACE !== $state->getLifecycleState()) {
			return null;
		}
		$instance = $state->getActiveWorkflowInstance();
		if (null === $instance || 'active' !== $instance->getExecutionState()) {
			return null;
		}
		if (($instance->getMarking()[self::PARENT_PLACE] ?? 0) <= 0) {
			return null;
		}

		return $instance;
	}

	private function buildTaskLabel(EditorialCommentThread $thread): string
	{
		$anchor = $thread->getBlockLabelSnapshot();
		$label = null !== $anchor && '' !== $anchor ?
			sprintf('Review comment on %s', $anchor) :
			sprintf('Review comment on %s #%d', $thread->getContextType(), $thread->getContextId());

		return mb_substr($label, 0, 128);
	}
}
