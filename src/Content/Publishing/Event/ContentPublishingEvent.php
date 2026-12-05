<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Post-commit domain event emitted when a publishable CMS object is published,
 * unpublished, archived, or scheduled.
 */
final class ContentPublishingEvent extends Event
{
	public function __construct(
		public readonly string $objectType,
		public readonly int $objectId,
		public readonly int $siteId,
		public readonly string $lifecycleState,
		public readonly ?string $slug = null,
		public readonly ?string $title = null,
		public readonly ?int $revisionNumber = null,
		public readonly ?\DateTimeImmutable $scheduledAt = null,
		public readonly ?int $actorId = null,
		public readonly bool $wasScheduled = false,
	) {
	}
}
