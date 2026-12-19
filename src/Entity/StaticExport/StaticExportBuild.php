<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\StaticExport;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\StaticExport\StaticExportBuildRepository;

/**
 * Operational build/trigger log row for static exports and JAMstack deploy hooks.
 *
 * Intentionally standalone (not a DbObject subclass) matching `webhook_deliveries`
 * and `content_preview_links` so high-volume build logs and debounce leases do
 * not bloat the `objects` single-table inheritance table. Documented in
 * `docs/database-objects.md`.
 */
#[ORM\Entity(repositoryClass: StaticExportBuildRepository::class)]
#[ORM\Table(name: 'static_export_builds')]
#[ORM\Index(name: 'idx_static_export_builds_site_created', columns: ['site_id', 'created_at'])]
#[ORM\Index(name: 'idx_static_export_builds_target_status', columns: ['target_id', 'status'])]
class StaticExportBuild
{
	public const string STATUS_QUEUED = 'queued';
	public const string STATUS_RUNNING = 'running';
	public const string STATUS_SUCCEEDED = 'succeeded';
	public const string STATUS_FAILED = 'failed';
	public const string STATUS_SKIPPED = 'skipped';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'target_id', type: Types::BIGINT)]
	private int $targetId;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_QUEUED;

	#[ORM\Column(name: 'trigger_source', type: Types::STRING, length: 24)]
	private string $triggerSource = 'manual';

	#[ORM\Column(name: 'triggered_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $triggeredByUserId = null;

	/** @var list<string> */
	#[ORM\Column(name: 'affected_paths', type: Types::JSON)]
	private array $affectedPaths = [];

	#[ORM\Column(name: 'page_count', type: Types::INTEGER)]
	private int $pageCount = 0;

	#[ORM\Column(name: 'asset_count', type: Types::INTEGER)]
	private int $assetCount = 0;

	#[ORM\Column(name: 'artifact_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $artifactPath = null;

	#[ORM\Column(name: 'manifest_sha256', type: Types::STRING, length: 64, nullable: true)]
	private ?string $manifestSha256 = null;

	#[ORM\Column(name: 'error_summary', type: Types::TEXT, nullable: true)]
	private ?string $errorSummary = null;

	#[ORM\Column(name: 'debounce_until', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $debounceUntil = null;

	#[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $finishedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, int $targetId, string $triggerSource = 'manual', ?int $triggeredByUserId = null)
	{
		$this->siteId = $siteId;
		$this->targetId = $targetId;
		$this->triggerSource = $triggerSource;
		$this->triggeredByUserId = $triggeredByUserId;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getTargetId(): int
	{
		return $this->targetId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getTriggerSource(): string
	{
		return $this->triggerSource;
	}

	public function getTriggeredByUserId(): ?int
	{
		return $this->triggeredByUserId;
	}

	/** @return list<string> */
	public function getAffectedPaths(): array
	{
		return $this->affectedPaths;
	}

	/** @param list<string> $paths */
	public function addAffectedPaths(array $paths): void
	{
		$merged = array_values(array_unique(array_merge($this->affectedPaths, array_filter($paths, 'is_string'))));
		$this->affectedPaths = array_slice($merged, 0, 500);
	}

	public function getPageCount(): int
	{
		return $this->pageCount;
	}

	public function getAssetCount(): int
	{
		return $this->assetCount;
	}

	public function getArtifactPath(): ?string
	{
		return $this->artifactPath;
	}

	public function getManifestSha256(): ?string
	{
		return $this->manifestSha256;
	}

	public function getErrorSummary(): ?string
	{
		return $this->errorSummary;
	}

	public function getDebounceUntil(): ?\DateTimeImmutable
	{
		return $this->debounceUntil;
	}

	public function setDebounceUntil(?\DateTimeImmutable $debounceUntil): void
	{
		$this->debounceUntil = $debounceUntil;
	}

	public function getStartedAt(): ?\DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function getFinishedAt(): ?\DateTimeImmutable
	{
		return $this->finishedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function markRunning(): void
	{
		$this->status = self::STATUS_RUNNING;
		$this->startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function markSucceeded(int $pageCount, int $assetCount, ?string $artifactPath = null, ?string $manifestSha256 = null): void
	{
		$this->status = self::STATUS_SUCCEEDED;
		$this->pageCount = $pageCount;
		$this->assetCount = $assetCount;
		$this->artifactPath = $artifactPath;
		$this->manifestSha256 = $manifestSha256;
		$this->errorSummary = null;
		$this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function markFailed(string $errorSummary): void
	{
		$this->status = self::STATUS_FAILED;
		$this->errorSummary = substr($errorSummary, 0, 2000);
		$this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function markSkipped(string $reason): void
	{
		$this->status = self::STATUS_SKIPPED;
		$this->errorSummary = substr($reason, 0, 2000);
		$this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'targetId' => $this->targetId,
			'status' => $this->status,
			'triggerSource' => $this->triggerSource,
			'triggeredByUserId' => $this->triggeredByUserId,
			'affectedPaths' => $this->affectedPaths,
			'pageCount' => $this->pageCount,
			'assetCount' => $this->assetCount,
			'artifactPath' => $this->artifactPath,
			'manifestSha256' => $this->manifestSha256,
			'errorSummary' => $this->errorSummary,
			'startedAt' => $this->startedAt?->format(\DateTimeInterface::ATOM),
			'finishedAt' => $this->finishedAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
