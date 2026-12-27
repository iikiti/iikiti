<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

/**
 * Validated, non-secret configuration describing where an external plugin is
 * obtained from and how updates are tracked.
 */
final readonly class ExternalSourceConfig
{
	public function __construct(
		public string $provider,
		public ExternalTrackingMode $trackingMode,
		public ExternalVersionPolicy $versionPolicy = ExternalVersionPolicy::ExcludeMajor,
		public bool $allowPrerelease = false,
		public ?string $repoUrl = null,
		public ?ExternalGitHostType $gitHostType = null,
		public ?string $subpath = null,
		public ?string $trackedRef = null,
		public ExternalAuthType $authType = ExternalAuthType::None,
		public ?string $sshKnownHosts = null,
		public ?string $stagedUploadId = null,
		public ?string $expectedSlug = null,
		public int|string|null $actorUserId = null,
	) {
	}
}
