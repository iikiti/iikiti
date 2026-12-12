<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestItemRepository;

#[ORM\Entity(repositoryClass: DsarRequestItemRepository::class)]
#[ORM\Table(name: 'dsar_request_items')]
class DsarRequestItem
{
	public const string STATUS_PENDING = 'pending';
	public const string STATUS_RUNNING = 'running';
	public const string STATUS_COMPLETED = 'completed';
	public const string STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: DsarRequest::class)]
	#[ORM\JoinColumn(name: 'request_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private DsarRequest $request;

	#[ORM\Column(name: 'contributor_key', type: Types::STRING, length: 120)]
	private string $contributorKey;

	#[ORM\Column(name: 'plugin_slug', type: Types::STRING, length: 80)]
	private string $pluginSlug;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
	private ?string $outcome = null;

	#[ORM\Column(name: 'record_count', type: Types::INTEGER)]
	private int $recordCount = 0;

	#[ORM\Column(name: 'affected_count', type: Types::INTEGER)]
	private int $affectedCount = 0;

	#[ORM\Column(name: 'retained_count', type: Types::INTEGER)]
	private int $retainedCount = 0;

	#[ORM\Column(name: 'legal_hold_reason', type: Types::TEXT, nullable: true)]
	private ?string $legalHoldReason = null;

	#[ORM\Column(name: 'blocking_reason', type: Types::TEXT, nullable: true)]
	private ?string $blockingReason = null;

	#[ORM\Column(name: 'error_message', type: Types::TEXT, nullable: true)]
	private ?string $errorMessage = null;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'details_json', type: Types::JSON)]
	private array $detailsJson = [];

	#[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'finished_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $finishedAt = null;

	public function __construct(DsarRequest $request, string $contributorKey, string $pluginSlug)
	{
		$this->request = $request;
		$this->contributorKey = $contributorKey;
		$this->pluginSlug = $pluginSlug;
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getRequest(): DsarRequest
	{
		return $this->request;
	}

	public function getContributorKey(): string
	{
		return $this->contributorKey;
	}

	public function getPluginSlug(): string
	{
		return $this->pluginSlug;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function getOutcome(): ?string
	{
		return $this->outcome;
	}

	public function setOutcome(?string $outcome): self
	{
		$this->outcome = $outcome;

		return $this;
	}

	public function getRecordCount(): int
	{
		return $this->recordCount;
	}

	public function setRecordCount(int $recordCount): self
	{
		$this->recordCount = $recordCount;

		return $this;
	}

	public function getAffectedCount(): int
	{
		return $this->affectedCount;
	}

	public function setAffectedCount(int $affectedCount): self
	{
		$this->affectedCount = $affectedCount;

		return $this;
	}

	public function getRetainedCount(): int
	{
		return $this->retainedCount;
	}

	public function setRetainedCount(int $retainedCount): self
	{
		$this->retainedCount = $retainedCount;

		return $this;
	}

	public function getLegalHoldReason(): ?string
	{
		return $this->legalHoldReason;
	}

	public function setLegalHoldReason(?string $legalHoldReason): self
	{
		$this->legalHoldReason = $legalHoldReason;

		return $this;
	}

	public function getBlockingReason(): ?string
	{
		return $this->blockingReason;
	}

	public function setBlockingReason(?string $blockingReason): self
	{
		$this->blockingReason = $blockingReason;

		return $this;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	public function setErrorMessage(?string $errorMessage): self
	{
		$this->errorMessage = $errorMessage;

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getDetailsJson(): array
	{
		return $this->detailsJson;
	}

	/**
	 * @param array<string, mixed> $detailsJson
	 */
	public function setDetailsJson(array $detailsJson): self
	{
		$this->detailsJson = $detailsJson;

		return $this;
	}

	public function markStarted(): self
	{
		$this->status = self::STATUS_RUNNING;
		$this->startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->errorMessage = null;

		return $this;
	}

	public function markFinished(string $status): self
	{
		$this->status = $status;
		$this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'contributorKey' => $this->contributorKey,
			'pluginSlug' => $this->pluginSlug,
			'status' => $this->status,
			'outcome' => $this->outcome,
			'recordCount' => $this->recordCount,
			'affectedCount' => $this->affectedCount,
			'retainedCount' => $this->retainedCount,
			'legalHoldReason' => $this->legalHoldReason,
			'blockingReason' => $this->blockingReason,
			'errorMessage' => $this->errorMessage,
			'details' => $this->detailsJson,
			'startedAt' => $this->startedAt?->format(\DateTimeInterface::ATOM),
			'finishedAt' => $this->finishedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
