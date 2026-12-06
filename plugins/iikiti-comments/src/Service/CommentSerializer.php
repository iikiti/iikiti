<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Service;

use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\Comments\Entity\Comment;

/**
 * Explicitly whitelists serialized comment fields so PII (author_email,
 * ip_hash, spam_signals) is never leaked on public endpoints.
 */
final readonly class CommentSerializer
{
	/**
	 * @return array<string, mixed>
	 */
	public function serializePublic(Comment $comment, ?User $viewer = null): array
	{
		$isDeleted = $comment->isDeleted();
		$viewerId = null !== $viewer ? (int) $viewer->getId() : 0;
		$isOwner = $viewerId > 0 && (int) $comment->getCreatorId() === $viewerId;

		return [
			'id' => (int) $comment->getId(),
			'targetId' => $comment->getTargetId(),
			'parentId' => $comment->getParentId(),
			'rootId' => $comment->getRootId(),
			'depth' => $comment->getDepth(),
			'deleted' => $isDeleted,
			'authorName' => $isDeleted ? null : ($comment->getAuthorName() ?? 'Anonymous'),
			'authorUrl' => $isDeleted ? null : $comment->getAuthorUrl(),
			'bodyHtml' => $isDeleted ? '<p><em>[Comment deleted]</em></p>' : ($comment->getBodyHtml() ?? ''),
			'createdAt' => $comment->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			'editedAt' => $isDeleted ? null : $comment->getEditedAt()?->format(\DateTimeInterface::ATOM),
			'isOwner' => !$isDeleted && $isOwner,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function serializeAdmin(Comment $comment): array
	{
		return [
			'id' => (int) $comment->getId(),
			'siteId' => (int) $comment->getSiteId(),
			'targetId' => $comment->getTargetId(),
			'targetType' => $comment->getTargetType(),
			'parentId' => $comment->getParentId(),
			'rootId' => $comment->getRootId(),
			'depth' => $comment->getDepth(),
			'status' => $comment->getStatus(),
			'isPublished' => (bool) $comment->isPublished(),
			'creatorId' => (int) $comment->getCreatorId(),
			'authorName' => $comment->getAuthorName(),
			'authorEmail' => $comment->getAuthorEmail(),
			'authorUrl' => $comment->getAuthorUrl(),
			'bodyHtml' => $comment->getBodyHtml(),
			'bodyText' => $comment->getBodyText(),
			'spamScore' => $comment->getSpamScore(),
			'spamSignals' => $comment->getSpamSignals(),
			'createdAt' => $comment->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			'editedAt' => $comment->getEditedAt()?->format(\DateTimeInterface::ATOM),
			'deletedAt' => $comment->getDeletedAt()?->format(\DateTimeInterface::ATOM),
		];
	}
}
