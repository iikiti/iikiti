<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Event;

/**
 * Lifecycle events dispatched after content publishing state transitions commit.
 */
final class ContentPublishingEvents
{
	public const SUBMITTED_FOR_REVIEW = 'iikiti.content.submitted_for_review';
	public const APPROVED = 'iikiti.content.approved';
	public const CHANGES_REQUESTED = 'iikiti.content.changes_requested';
	public const PUBLISHED = 'iikiti.content.published';
	public const UNPUBLISHED = 'iikiti.content.unpublished';
	public const ARCHIVED = 'iikiti.content.archived';
	public const SCHEDULED = 'iikiti.content.scheduled';

	private function __construct()
	{
	}
}
