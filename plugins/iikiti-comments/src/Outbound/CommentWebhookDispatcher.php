<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Outbound;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\Extension\Comments\Entity\Comment;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CommentWebhookDispatcher
{
	public function __construct(
		private EventDispatcherInterface $eventDispatcher,
	) {
	}

	public function dispatch(Site $site, Comment $comment, string $eventType): void
	{
		$siteId = (int) $site->getId();
		$commentId = (int) $comment->getId();

		$isDeleted = $comment->isDeleted();

		$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
			siteId: $siteId,
			eventType: $eventType,
			data: [
				'comment_id' => $commentId,
				'target_id' => $comment->getTargetId(),
				'target_type' => $comment->getTargetType(),
				'parent_id' => $comment->getParentId(),
				'depth' => $comment->getDepth(),
				'status' => $comment->getStatus(),
				'author_name' => $isDeleted ? null : $comment->getAuthorName(),
				'body_text' => $isDeleted ? null : $comment->getBodyText(),
				'created_at' => $comment->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			],
			idempotencyKey: sprintf('%s_%d_%d', str_replace('.', '_', $eventType), $commentId, time()),
			filterAttributes: [
				'object_type' => (string) ($comment->getTargetType() ?? ''),
				'status' => $comment->getStatus(),
			],
		));
	}
}
