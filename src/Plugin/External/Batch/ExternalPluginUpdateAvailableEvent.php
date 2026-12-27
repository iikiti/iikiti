<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Batch;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched post-commit when an external plugin update check discovers a
 * newly available update (version or commit SHA) for a tracked plugin.
 */
final class ExternalPluginUpdateAvailableEvent extends Event
{
	public function __construct(
		public readonly string $slug,
		public readonly string $currentVersion,
		public readonly ?string $availableVersion,
		public readonly ?string $availableRef,
		public readonly ?string $availableCommitSha,
		public readonly string $provider,
		public readonly ?string $repoUrl,
		public readonly ?string $blockedMajorVersion,
	) {
	}
}
