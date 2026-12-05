<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Event;

/**
 * Lifecycle events dispatched after content publishing state transitions commit.
 */
final class ContentPublishingEvents
{
	public const PUBLISHED = 'iikiti.content.published';
	public const UNPUBLISHED = 'iikiti.content.unpublished';
	public const ARCHIVED = 'iikiti.content.archived';
	public const SCHEDULED = 'iikiti.content.scheduled';

	private function __construct()
	{
	}
}
