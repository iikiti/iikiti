<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Plugin;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;

/**
 * Operational tracking and update-check metadata for plugins installed from
 * external sources outside the iikiti store (e.g. Git repositories or direct
 * ZIP archive uploads).
 *
 * Credentials are never stored in this table — they live encrypted via
 * {@see \iikiti\CMS\Secrets\SecretsApi} in {@see \iikiti\CMS\Plugin\External\ExternalPluginCredentialStore}.
 */
#[ORM\Entity(repositoryClass: ExternalPluginSourceRepository::class)]
#[ORM\Table(name: 'external_plugin_sources')]
#[ORM\UniqueConstraint(name: 'uniq_external_plugin_slug', columns: ['plugin_slug'])]
#[ORM\Index(name: 'idx_external_plugin_provider', columns: ['provider'])]
class ExternalPluginSource
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string|null $id = null;

	#[ORM\Column(name: 'plugin_slug', type: Types::STRING, length: 128)]
	private string $pluginSlug;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $provider;

	#[ORM\Column(name: 'repo_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $repoUrl = null;

	#[ORM\Column(name: 'git_host_type', type: Types::STRING, length: 32, nullable: true)]
	private ?string $gitHostType = null;

	#[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
	private ?string $subpath = null;

	#[ORM\Column(name: 'tracking_mode', type: Types::STRING, length: 32)]
	private string $trackingMode = 'manual';

	#[ORM\Column(name: 'tracked_ref', type: Types::STRING, length: 255, nullable: true)]
	private ?string $trackedRef = null;

	#[ORM\Column(name: 'version_policy', type: Types::STRING, length: 32)]
	private string $versionPolicy = 'exclude_major';

	#[ORM\Column(name: 'allow_prerelease', type: Types::BOOLEAN)]
	private bool $allowPrerelease = false;

	#[ORM\Column(name: 'auth_type', type: Types::STRING, length: 32)]
	private string $authType = 'none';

	#[ORM\Column(name: 'ssh_known_hosts', type: Types::TEXT, nullable: true)]
	private ?string $sshKnownHosts = null;

	#[ORM\Column(name: 'installed_ref', type: Types::STRING, length: 255, nullable: true)]
	private ?string $installedRef = null;

	#[ORM\Column(name: 'installed_commit_sha', type: Types::STRING, length: 64, nullable: true)]
	private ?string $installedCommitSha = null;

	#[ORM\Column(name: 'latest_available_version', type: Types::STRING, length: 64, nullable: true)]
	private ?string $latestAvailableVersion = null;

	#[ORM\Column(name: 'latest_available_ref', type: Types::STRING, length: 255, nullable: true)]
	private ?string $latestAvailableRef = null;

	#[ORM\Column(name: 'latest_available_commit_sha', type: Types::STRING, length: 64, nullable: true)]
	private ?string $latestAvailableCommitSha = null;

	#[ORM\Column(name: 'latest_release_notes', type: Types::TEXT, nullable: true)]
	private ?string $latestReleaseNotes = null;

	#[ORM\Column(name: 'blocked_major_version', type: Types::STRING, length: 64, nullable: true)]
	private ?string $blockedMajorVersion = null;

	#[ORM\Column(name: 'last_checked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastCheckedAt = null;

	#[ORM\Column(name: 'last_check_error', type: Types::TEXT, nullable: true)]
	private ?string $lastCheckError = null;

	#[ORM\Column(name: 'warning_acknowledged_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $warningAcknowledgedAt;

	#[ORM\Column(name: 'warning_acknowledged_by', type: Types::BIGINT, nullable: true)]
	private int|string|null $warningAcknowledgedBy = null;

	#[ORM\Column(name: 'warning_version', type: Types::STRING, length: 32)]
	private string $warningVersion;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		string $pluginSlug,
		string $provider,
		string $trackingMode,
		string $warningVersion,
		int|string|null $warningAcknowledgedBy = null,
		?\DateTimeImmutable $warningAcknowledgedAt = null,
	) {
		$now = new \DateTimeImmutable();
		$this->pluginSlug = $pluginSlug;
		$this->provider = $provider;
		$this->trackingMode = $trackingMode;
		$this->warningVersion = $warningVersion;
		$this->warningAcknowledgedBy = $warningAcknowledgedBy;
		$this->warningAcknowledgedAt = $warningAcknowledgedAt ?? $now;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getPluginSlug(): string
	{
		return $this->pluginSlug;
	}

	public function getProvider(): string
	{
		return $this->provider;
	}

	public function setProvider(string $provider): void
	{
		$this->provider = $provider;
		$this->touch();
	}

	public function getRepoUrl(): ?string
	{
		return $this->repoUrl;
	}

	public function setRepoUrl(?string $repoUrl): void
	{
		$this->repoUrl = $repoUrl;
		$this->touch();
	}

	public function getGitHostType(): ?string
	{
		return $this->gitHostType;
	}

	public function setGitHostType(?string $gitHostType): void
	{
		$this->gitHostType = $gitHostType;
		$this->touch();
	}

	public function getSubpath(): ?string
	{
		return $this->subpath;
	}

	public function setSubpath(?string $subpath): void
	{
		$this->subpath = $subpath;
		$this->touch();
	}

	public function getTrackingMode(): string
	{
		return $this->trackingMode;
	}

	public function setTrackingMode(string $trackingMode): void
	{
		$this->trackingMode = $trackingMode;
		$this->touch();
	}

	public function getTrackedRef(): ?string
	{
		return $this->trackedRef;
	}

	public function setTrackedRef(?string $trackedRef): void
	{
		$this->trackedRef = $trackedRef;
		$this->touch();
	}

	public function getVersionPolicy(): string
	{
		return $this->versionPolicy;
	}

	public function setVersionPolicy(string $versionPolicy): void
	{
		$this->versionPolicy = $versionPolicy;
		$this->touch();
	}

	public function isAllowPrerelease(): bool
	{
		return $this->allowPrerelease;
	}

	public function setAllowPrerelease(bool $allowPrerelease): void
	{
		$this->allowPrerelease = $allowPrerelease;
		$this->touch();
	}

	public function getAuthType(): string
	{
		return $this->authType;
	}

	public function setAuthType(string $authType): void
	{
		$this->authType = $authType;
		$this->touch();
	}

	public function getSshKnownHosts(): ?string
	{
		return $this->sshKnownHosts;
	}

	public function setSshKnownHosts(?string $sshKnownHosts): void
	{
		$this->sshKnownHosts = $sshKnownHosts;
		$this->touch();
	}

	public function getInstalledRef(): ?string
	{
		return $this->installedRef;
	}

	public function setInstalledRef(?string $installedRef): void
	{
		$this->installedRef = $installedRef;
		$this->touch();
	}

	public function getInstalledCommitSha(): ?string
	{
		return $this->installedCommitSha;
	}

	public function setInstalledCommitSha(?string $installedCommitSha): void
	{
		$this->installedCommitSha = $installedCommitSha;
		$this->touch();
	}

	public function getLatestAvailableVersion(): ?string
	{
		return $this->latestAvailableVersion;
	}

	public function getLatestAvailableRef(): ?string
	{
		return $this->latestAvailableRef;
	}

	public function getLatestAvailableCommitSha(): ?string
	{
		return $this->latestAvailableCommitSha;
	}

	public function getLatestReleaseNotes(): ?string
	{
		return $this->latestReleaseNotes;
	}

	public function getBlockedMajorVersion(): ?string
	{
		return $this->blockedMajorVersion;
	}

	public function getLastCheckedAt(): ?\DateTimeImmutable
	{
		return $this->lastCheckedAt;
	}

	public function getLastCheckError(): ?string
	{
		return $this->lastCheckError;
	}

	public function recordUpdateCheck(
		?string $availableVersion,
		?string $availableRef,
		?string $availableCommitSha,
		?string $releaseNotes,
		?string $blockedMajorVersion,
		?string $error = null,
	): void {
		$this->latestAvailableVersion = $availableVersion;
		$this->latestAvailableRef = $availableRef;
		$this->latestAvailableCommitSha = $availableCommitSha;
		$this->latestReleaseNotes = $releaseNotes;
		$this->blockedMajorVersion = $blockedMajorVersion;
		$this->lastCheckError = $error;
		$this->lastCheckedAt = new \DateTimeImmutable();
		$this->touch();
	}

	public function clearAvailableUpdate(): void
	{
		$this->latestAvailableVersion = null;
		$this->latestAvailableRef = null;
		$this->latestAvailableCommitSha = null;
		$this->latestReleaseNotes = null;
		$this->blockedMajorVersion = null;
		$this->lastCheckError = null;
		$this->touch();
	}

	public function getWarningAcknowledgedAt(): \DateTimeImmutable
	{
		return $this->warningAcknowledgedAt;
	}

	public function getWarningAcknowledgedBy(): int|string|null
	{
		return $this->warningAcknowledgedBy;
	}

	public function getWarningVersion(): string
	{
		return $this->warningVersion;
	}

	public function acknowledgeWarning(string $warningVersion, int|string|null $userId): void
	{
		$this->warningVersion = $warningVersion;
		$this->warningAcknowledgedBy = $userId;
		$this->warningAcknowledgedAt = new \DateTimeImmutable();
		$this->touch();
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function hasUpdateAvailable(): bool
	{
		return null !== $this->latestAvailableVersion || null !== $this->latestAvailableCommitSha;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(bool $hasCredentials = false): array
	{
		return [
			'pluginSlug' => $this->pluginSlug,
			'provider' => $this->provider,
			'repoUrl' => $this->repoUrl,
			'gitHostType' => $this->gitHostType,
			'subpath' => $this->subpath,
			'trackingMode' => $this->trackingMode,
			'trackedRef' => $this->trackedRef,
			'versionPolicy' => $this->versionPolicy,
			'allowPrerelease' => $this->allowPrerelease,
			'authType' => $this->authType,
			'hasCredentials' => $hasCredentials,
			'hasSshKnownHosts' => null !== $this->sshKnownHosts && '' !== trim($this->sshKnownHosts),
			'installedRef' => $this->installedRef,
			'installedCommitSha' => $this->installedCommitSha,
			'latestAvailableVersion' => $this->latestAvailableVersion,
			'latestAvailableRef' => $this->latestAvailableRef,
			'latestAvailableCommitSha' => $this->latestAvailableCommitSha,
			'latestReleaseNotes' => $this->latestReleaseNotes,
			'blockedMajorVersion' => $this->blockedMajorVersion,
			'hasUpdateAvailable' => $this->hasUpdateAvailable(),
			'lastCheckedAt' => $this->lastCheckedAt?->format(\DateTimeInterface::ATOM),
			'lastCheckError' => $this->lastCheckError,
			'warningAcknowledgedAt' => $this->warningAcknowledgedAt->format(\DateTimeInterface::ATOM),
			'warningAcknowledgedBy' => null !== $this->warningAcknowledgedBy ? (string) $this->warningAcknowledgedBy : null,
			'warningVersion' => $this->warningVersion,
		];
	}

	/**
	 * Non-secret metadata subset persisted in `.iikiti-install.json`.
	 *
	 * @return array<string, mixed>
	 */
	public function toInstallMetadata(): array
	{
		return [
			'provider' => $this->provider,
			'repoUrl' => $this->repoUrl,
			'trackingMode' => $this->trackingMode,
			'trackedRef' => $this->trackedRef,
			'versionPolicy' => $this->versionPolicy,
			'installedRef' => $this->installedRef,
			'installedCommitSha' => $this->installedCommitSha,
			'warningAcknowledgedAt' => $this->warningAcknowledgedAt->format(\DateTimeInterface::ATOM),
			'warningVersion' => $this->warningVersion,
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
