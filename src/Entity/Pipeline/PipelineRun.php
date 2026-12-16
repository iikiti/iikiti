<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Pipeline;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Pipeline\PipelineRunRepository;

#[ORM\Entity(repositoryClass: PipelineRunRepository::class)]
#[ORM\Table(name: 'pipeline_runs')]
class PipelineRun
{
	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_SUSPENDED = 'suspended';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_FAILED = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'run_uuid', type: Types::STRING, length: 36, unique: true)]
	private string $runUuid;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId;

	#[ORM\ManyToOne(targetEntity: Pipeline::class)]
	#[ORM\JoinColumn(name: 'pipeline_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private Pipeline $pipeline;

	#[ORM\ManyToOne(targetEntity: PipelineVersion::class)]
	#[ORM\JoinColumn(name: 'pipeline_version_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private PipelineVersion $pipelineVersion;

	#[ORM\Column(name: 'trigger_key', type: Types::STRING, length: 160)]
	private string $triggerKey;

	#[ORM\Column(name: 'execution_mode', type: Types::STRING, length: 16)]
	private string $executionMode;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_QUEUED;

	#[ORM\Column(name: 'correlation_id', type: Types::STRING, length: 120, nullable: true)]
	private ?string $correlationId = null;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 160, nullable: true)]
	private ?string $idempotencyKey = null;

	#[ORM\Column(name: 'parent_run_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $parentRunId = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'trigger_payload_summary', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $triggerPayloadSummary = null;

	#[ORM\Column(name: 'error_summary', type: Types::TEXT, nullable: true)]
	private ?string $errorSummary = null;

	#[ORM\Column(name: 'retry_count', type: Types::INTEGER, options: ['default' => 0])]
	private int $retryCount = 0;

	#[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'finished_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $finishedAt = null;

	#[ORM\Column(name: 'duration_ms', type: Types::INTEGER, nullable: true)]
	private ?int $durationMs = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param array<string, mixed>|null $triggerPayloadSummary
	 */
	public function __construct(
		string $runUuid,
		int $siteId,
		Pipeline $pipeline,
		PipelineVersion $pipelineVersion,
		string $triggerKey,
		string $executionMode,
		?string $correlationId = null,
		?string $idempotencyKey = null,
		?int $parentRunId = null,
		?array $triggerPayloadSummary = null,
	) {
		$this->runUuid = $runUuid;
		$this->siteId = $siteId;
		$this->pipeline = $pipeline;
		$this->pipelineVersion = $pipelineVersion;
		$this->triggerKey = $triggerKey;
		$this->executionMode = $executionMode;
		$this->correlationId = $correlationId;
		$this->idempotencyKey = $idempotencyKey;
		$this->parentRunId = $parentRunId;
		$this->triggerPayloadSummary = $triggerPayloadSummary;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getRunUuid(): string
	{
		return $this->runUuid;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getPipeline(): Pipeline
	{
		return $this->pipeline;
	}

	public function getPipelineVersion(): PipelineVersion
	{
		return $this->pipelineVersion;
	}

	public function getTriggerKey(): string
	{
		return $this->triggerKey;
	}

	public function getExecutionMode(): string
	{
		return $this->executionMode;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getCorrelationId(): ?string
	{
		return $this->correlationId;
	}

	public function getIdempotencyKey(): ?string
	{
		return $this->idempotencyKey;
	}

	public function getParentRunId(): ?int
	{
		return null !== $this->parentRunId ? (int) $this->parentRunId : null;
	}

	/** @return array<string, mixed>|null */
	public function getTriggerPayloadSummary(): ?array
	{
		return $this->triggerPayloadSummary;
	}

	public function getErrorSummary(): ?string
	{
		return $this->errorSummary;
	}

	public function getRetryCount(): int
	{
		return $this->retryCount;
	}

	public function incrementRetryCount(): self
	{
		++$this->retryCount;

		return $this;
	}

	public function markRunning(): self
	{
		$this->status = self::STATUS_RUNNING;
		$this->startedAt ??= new \DateTimeImmutable();

		return $this;
	}

	public function markCompleted(int $durationMs): self
	{
		$this->status = self::STATUS_COMPLETED;
		$this->finishedAt = new \DateTimeImmutable();
		$this->durationMs = $durationMs;
		$this->errorSummary = null;

		return $this;
	}

	public function markFailed(string $errorSummary, int $durationMs): self
	{
		$this->status = self::STATUS_FAILED;
		$this->errorSummary = $errorSummary;
		$this->finishedAt = new \DateTimeImmutable();
		$this->durationMs = $durationMs;

		return $this;
	}

	public function getStartedAt(): ?\DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function getFinishedAt(): ?\DateTimeImmutable
	{
		return $this->finishedAt;
	}

	public function getDurationMs(): ?int
	{
		return $this->durationMs;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
