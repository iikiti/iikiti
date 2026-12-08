<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\User;

final readonly class ReleaseExecutionContext
{
	public function __construct(
		public ContentRelease $release,
		public ?User $actor,
		public \DateTimeImmutable $now,
		public bool $isScheduled = false,
		public bool $force = false,
	) {
	}
}
