<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

final readonly class ExternalResolvedTarget
{
	public function __construct(
		public string $ref,
		public ?string $version = null,
		public ?string $commitSha = null,
		public ?string $releaseNotes = null,
		public ?string $blockedMajorVersion = null,
		public ?string $learnedSshKnownHosts = null,
	) {
	}

	/**
	 * @return array<string, string|null>
	 */
	public function toArray(): array
	{
		return [
			'ref' => $this->ref,
			'version' => $this->version,
			'commitSha' => $this->commitSha,
			'releaseNotes' => $this->releaseNotes,
			'blockedMajorVersion' => $this->blockedMajorVersion,
		];
	}
}
