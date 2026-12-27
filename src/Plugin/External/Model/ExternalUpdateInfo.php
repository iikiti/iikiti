<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

final readonly class ExternalUpdateInfo
{
	public function __construct(
		public bool $updateAvailable,
		public ?string $availableVersion = null,
		public ?string $availableRef = null,
		public ?string $availableCommitSha = null,
		public ?string $releaseNotes = null,
		public ?string $blockedMajorVersion = null,
		public ?string $learnedSshKnownHosts = null,
	) {
	}

	/**
	 * @return array<string, bool|string|null>
	 */
	public function toArray(): array
	{
		return [
			'updateAvailable' => $this->updateAvailable,
			'availableVersion' => $this->availableVersion,
			'availableRef' => $this->availableRef,
			'availableCommitSha' => $this->availableCommitSha,
			'releaseNotes' => $this->releaseNotes,
			'blockedMajorVersion' => $this->blockedMajorVersion,
		];
	}
}
