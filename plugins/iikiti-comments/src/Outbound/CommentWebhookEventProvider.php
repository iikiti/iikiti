<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Outbound;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

final readonly class CommentWebhookEventProvider implements WebhookEventProviderInterface
{
	#[\Override]
	public function getWebhookEvents(): array
	{
		$example = [
			'comment_id' => 101,
			'target_id' => 42,
			'target_type' => 'ct_blog_post',
			'parent_id' => null,
			'status' => 'approved',
			'author_name' => 'Jane Doe',
			'body_text' => 'Great article!',
		];

		return [
			new WebhookEventDescriptor('comment.created', 'Comments', 'Comment Created', 'Fired whenever a new comment is persisted.', $example),
			new WebhookEventDescriptor('comment.pending', 'Comments', 'Comment Pending Moderation', 'Fired when a comment enters the moderation queue.', $example),
			new WebhookEventDescriptor('comment.approved', 'Comments', 'Comment Approved', 'Fired when a comment is approved and published.', $example),
			new WebhookEventDescriptor('comment.rejected', 'Comments', 'Comment Rejected', 'Fired when a comment is rejected by a moderator.', $example),
			new WebhookEventDescriptor('comment.marked_spam', 'Comments', 'Comment Marked Spam', 'Fired when a comment is flagged or marked as spam.', $example),
			new WebhookEventDescriptor('comment.edited', 'Comments', 'Comment Edited', 'Fired when a comment is edited by its author.', $example),
			new WebhookEventDescriptor('comment.deleted', 'Comments', 'Comment Deleted', 'Fired when a comment is deleted.', $example),
		];
	}
}
