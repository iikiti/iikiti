<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Importers\Repository\ImportRunRepository;

/**
 * Tracks a single CMS migration import run (staged source, mapping/options,
 * dry-run preview summary, linked BatchJob, and terminal report).
 *
 * Standalone operational table (not a DbObject subtype); documented in
 * docs/database-objects.md alongside batch_jobs and redirect_rules.
 */
#[ORM\Entity(repositoryClass: ImportRunRepository::class)]
#[ORM\Table(name: 'import_runs')]
#[ORM\Index(name: 'idx_import_runs_site_created', columns: ['site_id', 'created_at'])]
#[ORM\Index(name: 'idx_import_runs_batch_job', columns: ['batch_job_id'])]
#[ORM\Index(name: 'idx_import_runs_status_expires', columns: ['status', 'expires_at'])]
class ImportRun
{
	public const string STATUS_STAGED = 'staged';
	public const string STATUS_PREVIEWED = 'previewed';
	public const string STATUS_QUEUED = 'queued';
	public const string STATUS_RUNNING = 'running';
	public const string STATUS_COMPLETED = 'completed';
	public const string STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';
	public const string STATUS_FAILED = 'failed';
	public const string STATUS_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	/** @phpstan-ignore property.unusedType */
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $driver;

	#[ORM\Column(name: 'input_mode', type: Types::STRING, length: 32)]
	private string $inputMode;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $status = self::STATUS_STAGED;

	#[ORM\Column(name: 'source_label', type: Types::STRING, length: 255)]
	private string $sourceLabel;

	#[ORM\Column(name: 'source_fingerprint', type: Types::STRING, length: 64)]
	private string $sourceFingerprint;

	#[ORM\Column(name: 'staging_dir', type: Types::STRING, length: 512, nullable: true)]
	private ?string $stagingDir = null;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'mapping_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $mappingConfig = [];

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'options_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $optionsConfig = [];

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'preview_summary', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $previewSummary = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'result_report', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $resultReport = null;

	#[ORM\Column(name: 'batch_job_id', type: Types::BIGINT, nullable: true)]
	private ?int $batchJobId = null;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT)]
	private int $createdByUserId;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	public function __construct(
		int $siteId,
		string $driver,
		string $inputMode,
		string $sourceLabel,
		string $sourceFingerprint,
		int $createdByUserId,
		?\DateTimeImmutable $expiresAt = null,
	) {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->driver = $driver;
		$this->inputMode = $inputMode;
		$this->sourceLabel = mb_substr(trim($sourceLabel), 0, 255);
		$this->sourceFingerprint = $sourceFingerprint;
		$this->createdByUserId = $createdByUserId;
		$this->createdAt = $now;
		$this->updatedAt = $now;
		$this->expiresAt = $expiresAt ?? $now->modify('+24 hours');
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getDriver(): string
	{
		return $this->driver;
	}

	public function getInputMode(): string
	{
		return $this->inputMode;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;
		$this->touch();

		return $this;
	}

	public function getSourceLabel(): string
	{
		return $this->sourceLabel;
	}

	public function getSourceFingerprint(): string
	{
		return $this->sourceFingerprint;
	}

	public function getStagingDir(): ?string
	{
		return $this->stagingDir;
	}

	public function setStagingDir(?string $stagingDir): self
	{
		$this->stagingDir = $stagingDir;
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed> */
	public function getMappingConfig(): array
	{
		return $this->mappingConfig;
	}

	/** @param array<string, mixed> $mappingConfig */
	public function setMappingConfig(array $mappingConfig): self
	{
		$this->mappingConfig = $mappingConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed> */
	public function getOptionsConfig(): array
	{
		return $this->optionsConfig;
	}

	/** @param array<string, mixed> $optionsConfig */
	public function setOptionsConfig(array $optionsConfig): self
	{
		$this->optionsConfig = $optionsConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getPreviewSummary(): ?array
	{
		return $this->previewSummary;
	}

	/** @param array<string, mixed>|null $previewSummary */
	public function setPreviewSummary(?array $previewSummary): self
	{
		$this->previewSummary = $previewSummary;
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getResultReport(): ?array
	{
		return $this->resultReport;
	}

	/** @param array<string, mixed>|null $resultReport */
	public function setResultReport(?array $resultReport): self
	{
		$this->resultReport = $resultReport;
		$this->touch();

		return $this;
	}

	public function getBatchJobId(): ?int
	{
		return $this->batchJobId;
	}

	public function setBatchJobId(?int $batchJobId): self
	{
		$this->batchJobId = $batchJobId;
		$this->touch();

		return $this;
	}

	public function getCreatedByUserId(): int
	{
		return $this->createdByUserId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(\DateTimeImmutable $expiresAt): self
	{
		$this->expiresAt = $expiresAt;
		$this->touch();

		return $this;
	}

	public function isTerminal(): bool
	{
		return in_array($this->status, [
			self::STATUS_COMPLETED,
			self::STATUS_COMPLETED_WITH_ERRORS,
			self::STATUS_FAILED,
			self::STATUS_CANCELLED,
		], true);
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
