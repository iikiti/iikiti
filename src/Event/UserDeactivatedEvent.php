<?php

declare(strict_types=1);

namespace iikiti\CMS\Event;

use iikiti\CMS\Entity\Object\User;
use Symfony\Contracts\EventDispatcher\Event;

final class UserDeactivatedEvent extends Event
{
	public function __construct(
		public readonly User $user,
		public readonly string $source,
		public readonly ?int $siteId = null,
	) {
	}
}
