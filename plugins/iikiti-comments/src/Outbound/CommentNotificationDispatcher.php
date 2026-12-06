<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Outbound;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Message\SendCommentNotification;
use iikiti\Extension\Comments\Repository\CommentRepository;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class CommentNotificationDispatcher
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private MessageBusInterface $messageBus,
		private CommentRepository $comments,
		private EntityManagerInterface $entityManager,
	) {
	}

	public function dispatch(Site $site, Comment $comment, string $eventType): void
	{
		$siteId = (int) $site->getId();
		$rulesTable = $this->tableNames->resolve('comment_notification_rules');
		$deliveriesTable = $this->tableNames->resolve('comment_notification_deliveries');

		$rules = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId AND enabled = TRUE', $rulesTable),
			['siteId' => $siteId],
		);

		foreach ($rules as $rule) {
			$triggers = $this->decodeJsonList($rule['trigger_events'] ?? '[]');
			if (!in_array($eventType, $triggers, true)) {
				continue;
			}

			$objectTypes = $this->decodeJsonList($rule['object_types'] ?? '[]');
			if ([] !== $objectTypes && !in_array((string) $comment->getTargetType(), $objectTypes, true)) {
				continue;
			}

			$mode = (string) ($rule['recipient_mode'] ?? 'custom_emails');
			// Never leak unmoderated/pending/spam replies to parent comment authors.
			if ('parent_author' === $mode && (Comment::STATUS_APPROVED !== $comment->getStatus() || $comment->isDeleted())) {
				continue;
			}

			$recipients = $this->resolveRecipients($siteId, $comment, $mode, $rule['recipient_emails'] ?? '[]');
			if ([] === $recipients) {
				continue;
			}

			$subject = $this->interpolate((string) ($rule['subject_template'] ?? 'Comment Notification'), $comment);
			$body = $this->interpolate((string) ($rule['body_template'] ?? '{{ body_text }}'), $comment);

			foreach (array_slice(array_values(array_unique($recipients)), 0, 20) as $recipient) {
				$deliveryId = (int) $this->connection->fetchOne(
					sprintf(
						'INSERT INTO %s (site_id, rule_id, comment_id, event_type, recipient, status, attempts) VALUES (:siteId, :ruleId, :commentId, :eventType, :recipient, :status, 0) RETURNING id',
						$deliveriesTable,
					),
					[
						'siteId' => $siteId,
						'ruleId' => (int) $rule['id'],
						'commentId' => (int) $comment->getId(),
						'eventType' => $eventType,
						'recipient' => $recipient,
						'status' => 'queued',
					],
				);

				$this->messageBus->dispatch(new SendCommentNotification(
					deliveryId: $deliveryId,
					siteId: $siteId,
					recipient: $recipient,
					subject: $subject,
					bodyText: $body,
				));
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function resolveRecipients(int $siteId, Comment $comment, string $mode, mixed $rawCustomEmails): array
	{
		if ('parent_author' === $mode) {
			$parentId = $comment->getParentId();
			if (null === $parentId) {
				return [];
			}
			$parent = $this->comments->findForSiteUnfiltered($siteId, $parentId);
			if (null === $parent || $parent->isDeleted()) {
				return [];
			}
			$email = $parent->getAuthorEmail();

			return (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) ? [$email] : [];
		}

		if ('target_author' === $mode) {
			$targetId = $comment->getTargetId();
			if (null === $targetId) {
				return [];
			}
			$target = $this->entityManager->find(DbObject::class, $targetId);
			$creatorId = null !== $target ? (int) $target->getCreatorId() : 0;
			if ($creatorId <= 0) {
				return [];
			}
			$author = $this->entityManager->find(User::class, $creatorId);
			$email = $author instanceof User ? ($author->getEmails()[0] ?? null) : null;

			return (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) ? [$email] : [];
		}

		$emails = [];
		foreach ($this->decodeJsonList($rawCustomEmails) as $candidate) {
			if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
				$emails[] = $candidate;
			}
		}

		return $emails;
	}

	private function interpolate(string $template, Comment $comment): string
	{
		return strtr($template, [
			'{{ comment_id }}' => (string) $comment->getId(),
			'{{ target_id }}' => (string) ($comment->getTargetId() ?? ''),
			'{{ target_type }}' => (string) ($comment->getTargetType() ?? ''),
			'{{ author_name }}' => (string) ($comment->getAuthorName() ?? 'Anonymous'),
			'{{ status }}' => $comment->getStatus(),
			'{{ body_text }}' => (string) ($comment->getBodyText() ?? ''),
		]);
	}

	/**
	 * @return list<string>
	 */
	private function decodeJsonList(mixed $raw): array
	{
		if (is_string($raw)) {
			$decoded = json_decode($raw, true);
		} else {
			$decoded = $raw;
		}
		if (!is_array($decoded)) {
			return [];
		}

		$out = [];
		foreach ($decoded as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return $out;
	}
}
