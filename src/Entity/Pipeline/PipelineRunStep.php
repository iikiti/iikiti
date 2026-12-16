<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Pipeline;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Pipeline\PipelineRunStepRepository;

#[ORM\Entity(repositoryClass: PipelineRunStepRepository::class)]
#[ORM\Table(name: 'pipeline_run_steps')]
class PipelineRunStep
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_RUNNING = 'running';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_SKIPPED = 'skipped';
	public const STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: PipelineRun::class)]
	#[ORM\JoinColumn(name: 'run_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private PipelineRun $run;

	#[ORM\Column(name: 'node_id', type: Types::STRING, length: 80)]
	private string $nodeId;

	#[ORM\Column(name: 'node_key', type: Types::STRING, length: 160)]
	private string $nodeKey;

	#[ORM\Column(name: 'node_kind', type: Types::STRING, length: 24)]
	private string $nodeKind;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
	private int $attempt = 1;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'input_summary_json', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $inputSummaryJson = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'output_summary_json', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $outputSummaryJson = null;

	#[ORM\Column(name: 'error_message', type: Types::TEXT, nullable: true)]
	private ?string $errorMessage = null;

	#[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'finished_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $finishedAt = null;

	#[ORM\Column(name: 'duration_ms', type: Types::INTEGER, nullable: true)]
	private ?int $durationMs = null;

	/**
	 * @param array<string, mixed>|null $inputSummaryJson
	 */
	public function __construct(
		PipelineRun $run,
		string $nodeId,
		string $nodeKey,
		string $nodeKind,
		int $attempt = 1,
		?array $inputSummaryJson = null,
	) {
		$this->run = $run;
		$this->nodeId = $nodeId;
		$this->nodeKey = $nodeKey;
		$this->nodeKind = $nodeKind;
		$this->attempt = $attempt;
		$this->inputSummaryJson = $inputSummaryJson;
		$this->startedAt = new \DateTimeImmutable();
		$this->status = self::STATUS_RUNNING;
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getRun(): PipelineRun
	{
		return $this->run;
	}

	public function getNodeId(): string
	{
		return $this->nodeId;
	}

	public function getNodeKey(): string
	{
		return $this->nodeKey;
	}

	public function getNodeKind(): string
	{
		return $this->nodeKind;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getAttempt(): int
	{
		return $this->attempt;
	}

	/** @return array<string, mixed>|null */
	public function getInputSummaryJson(): ?array
	{
		return $this->inputSummaryJson;
	}

	/** @return array<string, mixed>|null */
	public function getOutputSummaryJson(): ?array
	{
		return $this->outputSummaryJson;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	/** @param array<string, mixed>|null $outputSummaryJson */
	public function markCompleted(?array $outputSummaryJson, int $durationMs): self
	{
		$this->status = self::STATUS_COMPLETED;
		$this->outputSummaryJson = $outputSummaryJson;
		$this->finishedAt = new \DateTimeImmutable();
		$this->durationMs = $durationMs;

		return $this;
	}

	public function markSkipped(int $durationMs = 0): self
	{
		$this->status = self::STATUS_SKIPPED;
		$this->finishedAt = new \DateTimeImmutable();
		$this->durationMs = $durationMs;

		return $this;
	}

	public function markFailed(string $errorMessage, int $durationMs): self
	{
		$this->status = self::STATUS_FAILED;
		$this->errorMessage = $errorMessage;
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
}
