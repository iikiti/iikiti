<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Lifecycle;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched once per plugin package mutation AFTER container rebuild flushes
 * (or after rollback restores prior state on failure), regardless of active
 * site count.
 */
final class PluginPackageMutatedEvent extends Event
{
	public function __construct(
		public readonly string $slug,
		public readonly string $operation,
		public readonly ?string $version,
		public readonly string $path,
		public readonly ?int $actorId = null,
	) {
	}
}
