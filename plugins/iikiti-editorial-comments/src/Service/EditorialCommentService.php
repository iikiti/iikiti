<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Notification\NotificationDispatcher;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\Extension\EditorialComments\Entity\EditorialComment;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentMention;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentThread;
use iikiti\Extension\EditorialComments\Mail\EditorialCommentsEmailSenderProvider;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentRepository;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentThreadRepository;
use iikiti\Extension\EditorialComments\Security\EditorialCommentAccessPolicy;
use Symfony\Component\Mime\Address;

final readonly class EditorialCommentService
{
	public const int MAX_BODY_LENGTH = 4000;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private EditorialCommentThreadRepository $threads,
		private EditorialCommentRepository $comments,
		private UserRepository $users,
		private EditorialCommentAccessPolicy $accessPolicy,
		private MentionParser $mentionParser,
		private EditorialReviewTaskBridge $taskBridge,
		private EditorialCommentsSettings $settings,
		private EmailSenderInterface $emailSender,
		private ?AuditRecorder $auditRecorder = null,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
		private ?NotificationDispatcher $notificationDispatcher = null,
	) {
	}

	/**
	 * Batch-loads threads and comments in 2 queries (zero N+1) plus summary counts.
	 *
	 * @return array{
	 *     threads: list<array<string, mixed>>,
	 *     counts: array{openThreads: int, resolvedThreads: int, byBlock: array<string, int>},
	 * }
	 */
	public function listThreads(
		Site $site,
		string $contextType,
		int $contextId,
		?string $status = null,
		?string $blockId = null,
		?string $locale = null,
	): array {
		$siteId = (int) ($site->getId() ?? 0);
		$allThreads = $this->threads->findForTarget($siteId, $contextType, $contextId, null, null, $locale);

		$openThreads = 0;
		$resolvedThreads = 0;
		$byBlock = [];
		$filteredThreads = [];
		$threadIds = [];

		foreach ($allThreads as $thread) {
			if ($thread->isOpen()) {
				++$openThreads;
				$bId = $thread->getBlockId();
				if (null !== $bId && '' !== $bId) {
					$byBlock[$bId] = ($byBlock[$bId] ?? 0) + 1;
				}
			} else {
				++$resolvedThreads;
			}

			if (null !== $status && 'all' !== $status && $thread->getStatus() !== $status) {
				continue;
			}
			if (null !== $blockId && '' !== $blockId && $thread->getBlockId() !== $blockId) {
				continue;
			}
			$filteredThreads[] = $thread;
			$tid = $thread->getId();
			if (null !== $tid) {
				$threadIds[] = $tid;
			}
		}

		$commentsByThread = $this->comments->findGroupedByThreadIds($threadIds);

		return [
			'threads' => array_map(
				fn (EditorialCommentThread $thread): array => $this->serializeThread(
					$thread,
					$commentsByThread[$thread->getId() ?? 0] ?? [],
				),
				$filteredThreads,
			),
			'counts' => [
				'openThreads' => $openThreads,
				'resolvedThreads' => $resolvedThreads,
				'byBlock' => $byBlock,
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createThread(
		Site $site,
		User $actor,
		string $contextType,
		int $contextId,
		string $body,
		?string $blockId = null,
		?string $blockLabelSnapshot = null,
		?string $contentLocale = null,
	): array {
		$cleanBody = $this->validateBody($body);
		$siteId = (int) ($site->getId() ?? 0);
		$actorId = (int) ($actor->getId() ?? 0);
		$displayName = $this->displayName($actor);
		$mentionedUsers = $this->mentionParser->resolveSiteUsers($cleanBody, $site);
		$mentionedIds = array_values(array_filter(array_map(static fn (User $u): int => (int) ($u->getId() ?? 0), $mentionedUsers), static fn (int $id): bool => $id > 0));

		$thread = new EditorialCommentThread(
			$siteId,
			$contextType,
			$contextId,
			$actorId > 0 ? $actorId : null,
			$blockId,
			$blockLabelSnapshot,
			$contentLocale,
		);
		$comment = new EditorialComment(
			$thread,
			$siteId,
			$actorId > 0 ? $actorId : null,
			$displayName,
			$cleanBody,
			$mentionedIds,
		);

		$this->entityManager->persist($thread);
		$this->entityManager->persist($comment);
		$this->entityManager->flush();

		$mentions = $this->persistMentions($comment, $thread, $siteId, $mentionedUsers);
		$this->taskBridge->syncMentionsForThread($thread, $mentions, $actor, $site);
		$this->notifyMentionedUsers($site, $actor, $thread, $cleanBody, $mentionedUsers, $mentions, EditorialCommentsEmailSenderProvider::MENTION, $comment->getId());
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created editorial review thread #%d on %s #%d.', (int) $thread->getId(), $contextType, $contextId),
			action: 'editorial_comment_created',
			objectType: $contextType,
			objectId: $contextId,
			details: [
				'threadId' => $thread->getId(),
				'commentId' => $comment->getId(),
				'blockId' => $thread->getBlockId(),
				'mentionCount' => count($mentionedUsers),
			],
			siteId: $siteId,
		);

		return $this->serializeThread($thread, [$comment]);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function addReply(Site $site, User $actor, EditorialCommentThread $thread, string $body): array
	{
		$cleanBody = $this->validateBody($body);
		$siteId = (int) ($site->getId() ?? 0);
		$actorId = (int) ($actor->getId() ?? 0);
		$displayName = $this->displayName($actor);
		$mentionedUsers = $this->mentionParser->resolveSiteUsers($cleanBody, $site);
		$mentionedIds = array_values(array_filter(array_map(static fn (User $u): int => (int) ($u->getId() ?? 0), $mentionedUsers), static fn (int $id): bool => $id > 0));

		$comment = new EditorialComment(
			$thread,
			$siteId,
			$actorId > 0 ? $actorId : null,
			$displayName,
			$cleanBody,
			$mentionedIds,
		);
		$thread->incrementReplyCount();

		$this->entityManager->persist($comment);
		$this->entityManager->flush();

		$mentions = $this->persistMentions($comment, $thread, $siteId, $mentionedUsers);
		$this->taskBridge->syncMentionsForThread($thread, $mentions, $actor, $site);
		$commentId = $comment->getId();
		$this->notifyMentionedUsers($site, $actor, $thread, $cleanBody, $mentionedUsers, $mentions, EditorialCommentsEmailSenderProvider::MENTION, $commentId);

		// Also notify the thread creator on reply if active and not already mentioned.
		$creatorId = $thread->getCreatedByUserId();
		if (
			null !== $creatorId &&
			$creatorId !== $actorId &&
			!in_array($creatorId, $mentionedIds, true)
		) {
			$creator = $this->entityManager->find(User::class, $creatorId);
			if ($creator instanceof User && $this->accessPolicy->isMentionableEditorialUser($creator, $site)) {
				if (null !== $this->notificationDispatcher) {
					$anchorLabel = $thread->getBlockLabelSnapshot() ?? sprintf('%s #%d', $thread->getContextType(), $thread->getContextId());
					$excerpt = mb_strlen($cleanBody) > 280 ? mb_substr($cleanBody, 0, 277).'...' : $cleanBody;
					$this->notificationDispatcher->dispatch(new NotificationMessage(
						category: 'editorial.reply',
						title: sprintf('%s replied on %s', $this->displayName($actor), $anchorLabel),
						body: $excerpt,
						recipientUserIds: [$creatorId],
						siteId: $siteId,
						severity: NotificationSeverity::Info,
						actionUrl: '/admin/#/content/pages',
						entityType: 'editorial_comment_thread',
						entityId: $thread->getId(),
						actorUserId: $actorId > 0 ? $actorId : null,
						dedupeKey: null !== $commentId ? 'editorial_reply_'.$commentId : null,
					));
				} elseif ($this->settings->forSite($site)['notify_mentions_email']) {
					$this->sendEmail($site, $actor, $thread, $cleanBody, $creator, EditorialCommentsEmailSenderProvider::REPLY);
				}
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Replied to editorial review thread #%d.', (int) $thread->getId()),
			action: 'editorial_comment_created',
			objectType: $thread->getContextType(),
			objectId: $thread->getContextId(),
			details: [
				'threadId' => $thread->getId(),
				'commentId' => $comment->getId(),
				'mentionCount' => count($mentionedUsers),
			],
			siteId: $siteId,
		);

		return $this->serializeComment($comment);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function editComment(Site $site, User $actor, EditorialComment $comment, string $body): array
	{
		if ($comment->isDeleted()) {
			throw new \LogicException('Deleted comments cannot be edited.');
		}
		$cleanBody = $this->validateBody($body);
		$thread = $comment->getThread();
		$siteId = (int) ($site->getId() ?? 0);
		$previousMentionIds = $comment->getMentionedUserIds();

		$mentionedUsers = $this->mentionParser->resolveSiteUsers($cleanBody, $site);
		$mentionedIds = array_values(array_filter(array_map(static fn (User $u): int => (int) ($u->getId() ?? 0), $mentionedUsers), static fn (int $id): bool => $id > 0));

		$comment->edit($cleanBody, $mentionedIds);
		$thread->touchActivity();

		// Remove stale mention rows for usernames edited out of the comment.
		$removedMentionIds = array_values(array_diff($previousMentionIds, $mentionedIds));
		if ([] !== $removedMentionIds) {
			$mentionRepo = $this->entityManager->getRepository(EditorialCommentMention::class);
			$staleMentions = $mentionRepo->findBy([
				'comment' => $comment,
				'mentionedUserId' => $removedMentionIds,
			]);
			foreach ($staleMentions as $stale) {
				$this->entityManager->remove($stale);
			}
		}

		$newlyMentioned = array_values(array_filter(
			$mentionedUsers,
			static fn (User $u): bool => !in_array((int) ($u->getId() ?? 0), $previousMentionIds, true),
		));
		if ([] !== $newlyMentioned) {
			$mentions = $this->persistMentions($comment, $thread, $siteId, $newlyMentioned);
			$this->taskBridge->syncMentionsForThread($thread, $mentions, $actor, $site);
			$this->notifyMentionedUsers($site, $actor, $thread, $cleanBody, $newlyMentioned, $mentions, EditorialCommentsEmailSenderProvider::MENTION);
		}
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Edited editorial review comment #%d.', (int) $comment->getId()),
			action: 'editorial_comment_edited',
			objectType: $thread->getContextType(),
			objectId: $thread->getContextId(),
			details: [
				'threadId' => $thread->getId(),
				'commentId' => $comment->getId(),
				'newMentions' => count($newlyMentioned),
			],
			siteId: $siteId,
		);

		return $this->serializeComment($comment);
	}

	public function deleteComment(Site $site, User $actor, EditorialComment $comment): void
	{
		if ($comment->isDeleted()) {
			return;
		}
		$thread = $comment->getThread();
		$isReply = $this->isReplyComment($thread, $comment);

		$comment->softDelete();
		if ($isReply) {
			$thread->decrementReplyCount();
		} else {
			$thread->touchActivity();
		}

		// Clean up mention rows tied to the deleted comment.
		$staleMentions = $this->entityManager->getRepository(EditorialCommentMention::class)->findBy([
			'comment' => $comment,
		]);
		foreach ($staleMentions as $stale) {
			$this->entityManager->remove($stale);
		}

		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Deleted editorial review comment #%d.', (int) $comment->getId()),
			action: 'editorial_comment_deleted',
			objectType: $thread->getContextType(),
			objectId: $thread->getContextId(),
			details: [
				'threadId' => $thread->getId(),
				'commentId' => $comment->getId(),
			],
			siteId: (int) ($site->getId() ?? 0),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function resolveThread(Site $site, User $actor, EditorialCommentThread $thread): array
	{
		$threadId = $thread->getId();
		if (!$thread->isOpen()) {
			$comments = null !== $threadId ? $this->comments->findGroupedByThreadIds([$threadId]) : [];

			return $this->serializeThread($thread, $comments[$threadId ?? 0] ?? []);
		}

		$actorId = (int) ($actor->getId() ?? 0);
		$thread->resolve($actorId > 0 ? $actorId : null);
		$this->taskBridge->completeTasksForThread($thread);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Resolved editorial review thread #%d.', (int) $threadId),
			action: 'editorial_thread_resolved',
			objectType: $thread->getContextType(),
			objectId: $thread->getContextId(),
			details: ['threadId' => $threadId],
			siteId: (int) ($site->getId() ?? 0),
		);

		$comments = null !== $threadId ? $this->comments->findGroupedByThreadIds([$threadId]) : [];

		return $this->serializeThread($thread, $comments[$threadId ?? 0] ?? []);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function reopenThread(Site $site, User $actor, EditorialCommentThread $thread): array
	{
		$threadId = $thread->getId();
		if ($thread->isOpen()) {
			$comments = null !== $threadId ? $this->comments->findGroupedByThreadIds([$threadId]) : [];

			return $this->serializeThread($thread, $comments[$threadId ?? 0] ?? []);
		}

		$thread->reopen();
		$allMentions = $this->entityManager->getRepository(EditorialCommentMention::class)->findBy(['thread' => $thread]);
		$activeMentions = array_values(array_filter(
			$allMentions,
			static fn (EditorialCommentMention $m): bool => !$m->getComment()->isDeleted(),
		));
		$this->taskBridge->syncMentionsForThread($thread, $activeMentions, $actor, $site);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Reopened editorial review thread #%d.', (int) $threadId),
			action: 'editorial_thread_reopened',
			objectType: $thread->getContextType(),
			objectId: $thread->getContextId(),
			details: ['threadId' => $threadId],
			siteId: (int) ($site->getId() ?? 0),
		);

		$comments = null !== $threadId ? $this->comments->findGroupedByThreadIds([$threadId]) : [];

		return $this->serializeThread($thread, $comments[$threadId ?? 0] ?? []);
	}

	public function autoResolveOpenThreadsForObject(Site $site, int $objectId): int
	{
		$siteId = (int) ($site->getId() ?? 0);
		$openThreads = $this->threads->findBy([
			'siteId' => $siteId,
			'contextId' => $objectId,
			'status' => EditorialCommentThread::STATUS_OPEN,
		]);
		if ([] === $openThreads) {
			return 0;
		}
		foreach ($openThreads as $thread) {
			$thread->resolve(null);
			$this->taskBridge->completeTasksForThread($thread);
		}
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Auto-resolved %d open editorial review thread(s) on publish for object #%d.', count($openThreads), $objectId),
			action: 'editorial_thread_resolved',
			objectType: 'object',
			objectId: $objectId,
			details: ['autoResolvedCount' => count($openThreads)],
			siteId: $siteId,
			actorType: 'system',
		);

		return count($openThreads);
	}

	/**
	 * Site-scoped `@mention` autocomplete returning strictly active editorial
	 * users as `{ id, username, displayName }`.
	 *
	 * @return list<array{id: int, username: string, displayName: string}>
	 */
	public function searchMentionableUsers(Site $site, string $query = '', int $limit = 20): array
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return [];
		}
		$clampedLimit = max(1, min(20, $limit));
		$needle = strtolower(trim($query));

		$candidates = $this->loadMentionableCandidates($needle);
		$matches = [];
		foreach ($candidates as $user) {
			$userId = (int) ($user->getId() ?? 0);
			if ($userId <= 0) {
				continue;
			}
			if (!$this->accessPolicy->isMentionableEditorialUser($user, $site)) {
				continue;
			}
			$username = $user->getUsername() ?? '';
			$displayName = $this->displayName($user);
			if ('' !== $needle && !str_contains(strtolower($username), $needle) && !str_contains(strtolower($displayName), $needle)) {
				continue;
			}
			$matches[] = [
				'id' => $userId,
				'username' => $username,
				'displayName' => $displayName,
			];
			if (count($matches) >= $clampedLimit) {
				break;
			}
		}

		return $matches;
	}

	/**
	 * @return list<User>
	 */
	private function loadMentionableCandidates(string $needle): array
	{
		if (null !== $this->connection && null !== $this->tableNames) {
			$objectsTable = $this->tableNames->resolve('objects');
			$propsTable = $this->tableNames->resolve('object_properties');
			if ('' !== $needle) {
				$like = '%'.addcslashes($needle, '%_\\').'%';
				$ids = $this->connection->fetchFirstColumn(
					sprintf(
						"SELECT DISTINCT o.id
						 FROM %s o
						 INNER JOIN %s p ON p.object_id = o.id AND p.name IN ('username', 'displayName')
						 WHERE o.type = 'user' AND LOWER(p.value) LIKE :pattern ESCAPE '\\'
						 LIMIT 100",
						$objectsTable,
						$propsTable,
					),
					['pattern' => $like],
				);
			} else {
				$ids = $this->connection->fetchFirstColumn(
					sprintf("SELECT o.id FROM %s o WHERE o.type = 'user' ORDER BY o.id ASC LIMIT 100", $objectsTable),
				);
			}
			if ([] === $ids) {
				return [];
			}

			return $this->users->findBy(['id' => array_map(static fn (mixed $id): int => (int) $id, $ids)], null, null, null, ['filterBySite' => false]);
		}

		return $this->users->findAll(['filterBySite' => false]);
	}

	private function isReplyComment(EditorialCommentThread $thread, EditorialComment $comment): bool
	{
		$threadId = $thread->getId();
		$commentId = $comment->getId();
		if (null === $threadId || null === $commentId) {
			return false;
		}
		$first = $this->comments->findOneBy(['thread' => $thread], ['createdAt' => 'ASC', 'id' => 'ASC']);

		return $first instanceof EditorialComment && $first->getId() !== $commentId;
	}

	/**
	 * @param list<User> $mentionedUsers
	 *
	 * @return list<EditorialCommentMention>
	 */
	private function persistMentions(EditorialComment $comment, EditorialCommentThread $thread, int $siteId, array $mentionedUsers): array
	{
		$mentionRepo = $this->entityManager->getRepository(EditorialCommentMention::class);
		$commentId = $comment->getId();
		$threadId = $thread->getId();

		if (null !== $this->connection && null !== $this->tableNames && null !== $commentId && null !== $threadId) {
			$mentionsTable = $this->tableNames->resolve('editorial_comment_mentions');
			$now = new \DateTimeImmutable()->format('Y-m-d H:i:sP');
			foreach ($mentionedUsers as $user) {
				$userId = (int) ($user->getId() ?? 0);
				if ($userId <= 0) {
					continue;
				}
				$this->connection->executeStatement(
					sprintf(
						'INSERT INTO %s (comment_id, thread_id, site_id, mentioned_user_id, workflow_task_id, notified_at, created_at)
						 VALUES (:commentId, :threadId, :siteId, :userId, NULL, NULL, :now)
						 ON CONFLICT (comment_id, mentioned_user_id) DO NOTHING',
						$mentionsTable,
					),
					[
						'commentId' => $commentId,
						'threadId' => $threadId,
						'siteId' => $siteId,
						'userId' => $userId,
						'now' => $now,
					],
				);
			}

			return $mentionRepo->findBy(['comment' => $comment]);
		}

		$mentions = [];
		foreach ($mentionedUsers as $user) {
			$userId = (int) ($user->getId() ?? 0);
			if ($userId <= 0) {
				continue;
			}
			$existing = $mentionRepo->findOneBy([
				'comment' => $comment,
				'mentionedUserId' => $userId,
			]);
			if ($existing instanceof EditorialCommentMention) {
				$mentions[] = $existing;
				continue;
			}
			$mention = new EditorialCommentMention($comment, $thread, $siteId, $userId);
			$this->entityManager->persist($mention);
			$mentions[] = $mention;
		}
		if ([] !== $mentions) {
			$this->entityManager->flush();
		}

		return $mentions;
	}

	/**
	 * @param list<User>                    $mentionedUsers
	 * @param list<EditorialCommentMention> $mentions
	 */
	private function notifyMentionedUsers(
		Site $site,
		User $actor,
		EditorialCommentThread $thread,
		string $body,
		array $mentionedUsers,
		array $mentions,
		string $senderKey,
		?int $commentId = null,
	): void {
		if ([] === $mentionedUsers) {
			return;
		}
		if (null === $this->notificationDispatcher && !$this->settings->forSite($site)['notify_mentions_email']) {
			return;
		}
		$actorId = (int) ($actor->getId() ?? 0);
		$mentionsByUserId = [];
		foreach ($mentions as $mention) {
			$mentionsByUserId[$mention->getMentionedUserId()] = $mention;
		}
		$siteId = (int) ($site->getId() ?? 0);
		$category = EditorialCommentsEmailSenderProvider::REPLY === $senderKey ? 'editorial.reply' : 'editorial.mention';
		$excerpt = mb_strlen($body) > 280 ? mb_substr($body, 0, 277).'...' : $body;
		$anchorLabel = $thread->getBlockLabelSnapshot() ?? sprintf('%s #%d', $thread->getContextType(), $thread->getContextId());
		$authorName = $this->displayName($actor);

		if (null !== $this->notificationDispatcher) {
			$recipientIds = [];
			foreach ($mentionedUsers as $user) {
				$userId = (int) ($user->getId() ?? 0);
				if ($userId <= 0 || $userId === $actorId) {
					continue;
				}
				$mention = $mentionsByUserId[$userId] ?? null;
				if (null !== $mention && null !== $mention->getNotifiedAt()) {
					continue;
				}
				$recipientIds[] = $userId;
				$mention?->markNotified();
			}
			if ([] !== $recipientIds) {
				$title = 'editorial.reply' === $category ?
					sprintf('%s replied on %s', $authorName, $anchorLabel) :
					sprintf('%s mentioned you on %s', $authorName, $anchorLabel);
				$this->notificationDispatcher->dispatch(new NotificationMessage(
					category: $category,
					title: $title,
					body: $excerpt,
					recipientUserIds: $recipientIds,
					siteId: $siteId,
					severity: NotificationSeverity::Info,
					entityType: 'editorial_comment_thread',
					entityId: $thread->getId(),
					actorUserId: $actorId > 0 ? $actorId : null,
					actionUrl: '/admin/#/content/pages',
					dedupeKey: null !== $commentId ? 'editorial_mention_'.$commentId : 'editorial_thread_'.($thread->getId() ?? 0).'_'.substr(hash('xxh64', $body), 0, 12),
				));
			}

			return;
		}

		foreach ($mentionedUsers as $user) {
			$userId = (int) ($user->getId() ?? 0);
			if ($userId <= 0 || $userId === $actorId) {
				continue;
			}
			$mention = $mentionsByUserId[$userId] ?? null;
			if (null !== $mention && null !== $mention->getNotifiedAt()) {
				continue;
			}
			$this->sendEmail($site, $actor, $thread, $body, $user, $senderKey);
			$mention?->markNotified();
		}
	}

	private function sendEmail(
		Site $site,
		User $actor,
		EditorialCommentThread $thread,
		string $body,
		User $recipient,
		string $senderKey,
	): void {
		$emails = $recipient->getEmails() ?? [];
		$email = '';
		foreach ($emails as $candidate) {
			if ('' !== trim($candidate)) {
				$email = trim($candidate);
				break;
			}
		}
		if ('' === $email) {
			return;
		}
		$siteId = (int) ($site->getId() ?? 0);
		$excerpt = mb_strlen($body) > 280 ? mb_substr($body, 0, 277).'...' : $body;
		$this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $siteId,
			recipients: [new Address($email, $this->displayName($recipient))],
			context: [
				'authorName' => $this->displayName($actor),
				'excerpt' => $excerpt,
				'anchorLabel' => $thread->getBlockLabelSnapshot() ?? sprintf('%s #%d', $thread->getContextType(), $thread->getContextId()),
				'reviewUrl' => '',
			],
			deliveryMode: DeliveryMode::Auto,
		));
	}

	private function validateBody(string $body): string
	{
		$trimmed = trim($body);
		if ('' === $trimmed) {
			throw new \InvalidArgumentException('Comment body cannot be empty.');
		}
		if (mb_strlen($trimmed) > self::MAX_BODY_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Comment body cannot exceed %d characters.', self::MAX_BODY_LENGTH));
		}

		return $trimmed;
	}

	private function displayName(User $user): string
	{
		$displayName = trim((string) ($user->getProperties()->get('displayName')?->getValue() ?? ''));

		return '' !== $displayName ? $displayName : ($user->getUsername() ?? 'Editor');
	}

	/**
	 * @param list<EditorialComment> $comments
	 *
	 * @return array<string, mixed>
	 */
	private function serializeThread(EditorialCommentThread $thread, array $comments): array
	{
		return [
			'id' => $thread->getId(),
			'siteId' => $thread->getSiteId(),
			'contextType' => $thread->getContextType(),
			'contextId' => $thread->getContextId(),
			'contentLocale' => $thread->getContentLocale(),
			'blockId' => $thread->getBlockId(),
			'blockLabelSnapshot' => $thread->getBlockLabelSnapshot(),
			'status' => $thread->getStatus(),
			'workflowInstanceId' => $thread->getWorkflowInstanceId(),
			'createdByUserId' => $thread->getCreatedByUserId(),
			'resolvedByUserId' => $thread->getResolvedByUserId(),
			'resolvedAt' => $thread->getResolvedAt()?->format(\DateTimeInterface::ATOM),
			'replyCount' => $thread->getReplyCount(),
			'lastActivityAt' => $thread->getLastActivityAt()->format(\DateTimeInterface::ATOM),
			'createdAt' => $thread->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'comments' => array_map(fn (EditorialComment $c): array => $this->serializeComment($c), $comments),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeComment(EditorialComment $comment): array
	{
		return [
			'id' => $comment->getId(),
			'threadId' => $comment->getThread()->getId(),
			'authorUserId' => $comment->getAuthorUserId(),
			'authorDisplayName' => $comment->getAuthorDisplayName(),
			'body' => $comment->isDeleted() ? '' : $comment->getBody(),
			'mentionedUserIds' => $comment->getMentionedUserIds(),
			'editedAt' => $comment->getEditedAt()?->format(\DateTimeInterface::ATOM),
			'deletedAt' => $comment->getDeletedAt()?->format(\DateTimeInterface::ATOM),
			'isDeleted' => $comment->isDeleted(),
			'createdAt' => $comment->getCreatedAt()->format(\DateTimeInterface::ATOM),
		];
	}
}
