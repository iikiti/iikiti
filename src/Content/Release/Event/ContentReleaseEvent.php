<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class ContentReleaseEvent extends Event
{
	public function __construct(
		public readonly int $releaseId,
		public readonly int $siteId,
		public readonly string $releaseName,
		public readonly string $status,
		public readonly int $itemCount,
		public readonly ?int $actorId = null,
		public readonly bool $wasScheduled = false,
	) {
	}
}
