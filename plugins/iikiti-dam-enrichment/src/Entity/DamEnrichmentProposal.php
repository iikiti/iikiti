<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;

/**
 * Staged AI DAM enrichment proposal awaiting or having completed human review
 * in the Workflow Task Inbox.
 *
 * Stored as a standalone entity rather than a DbObject because it is a transient
 * workflow-scoped staging record tied to a WorkflowInstance and an
 * AbstractDigitalAsset, may hold large OCR payloads (up to 500 KB), and is
 * queried by `(asset_id, status)` for the publish gate.
 */
#[ORM\Entity(repositoryClass: DamEnrichmentProposalRepository::class)]
#[ORM\Table(name: 'dam_enrichment_proposals')]
#[ORM\Index(name: 'idx_dam_enrichment_asset_status', columns: ['asset_id', 'status'])]
#[ORM\Index(name: 'idx_dam_enrichment_status_created', columns: ['status', 'created_at'])]
#[ORM\UniqueConstraint(name: 'uniq_dam_enrichment_workflow_instance', columns: ['workflow_instance_id'])]
class DamEnrichmentProposal
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_SUPERSEDED = 'superseded';

	/** @var list<string> */
	public const ALLOWED_STATUSES = [
		self::STATUS_PENDING,
		self::STATUS_APPROVED,
		self::STATUS_REJECTED,
		self::STATUS_SUPERSEDED,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'asset_id', type: Types::BIGINT)]
	private int|string $assetId;

	#[ORM\Column(name: 'workflow_instance_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $workflowInstanceId = null;

	#[ORM\Column(type: Types::STRING, length: 16, options: ['default' => self::STATUS_PENDING])]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'asset_version', type: Types::INTEGER, nullable: true)]
	private ?int $assetVersion = null;

	#[ORM\Column(name: 'asset_checksum', type: Types::STRING, length: 64, nullable: true)]
	private ?string $assetChecksum = null;

	/** @var list<string> */
	#[ORM\Column(name: 'target_locales', type: Types::JSON, options: ['jsonb' => true])]
	private array $targetLocales = [];

	/** @var array<string,string>|null */
	#[ORM\Column(name: 'proposed_alt', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $proposedAlt = null;

	/** @var array<string,string>|null */
	#[ORM\Column(name: 'proposed_description', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $proposedDescription = null;

	/** @var list<string>|null */
	#[ORM\Column(name: 'proposed_tags', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $proposedTags = null;

	#[ORM\Column(name: 'proposed_ocr_text', type: Types::TEXT, nullable: true)]
	private ?string $proposedOcrText = null;

	#[ORM\Column(name: 'ocr_engine', type: Types::STRING, length: 32, nullable: true)]
	private ?string $ocrEngine = null;

	#[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
	private ?string $provider = null;

	#[ORM\Column(type: Types::STRING, length: 128, nullable: true)]
	private ?string $model = null;

	#[ORM\Column(name: 'decorative_suggested', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $decorativeSuggested = false;

	#[ORM\Column(name: 'review_notes', type: Types::TEXT, nullable: true)]
	private ?string $reviewNotes = null;

	#[ORM\Column(name: 'reviewed_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $reviewedByUserId = null;

	#[ORM\Column(name: 'reviewed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $reviewedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<string>              $targetLocales
	 * @param array<string,string>|null $proposedAlt
	 * @param array<string,string>|null $proposedDescription
	 * @param list<string>|null         $proposedTags
	 */
	public function __construct(
		int|string $assetId,
		array $targetLocales,
		?int $assetVersion = null,
		?string $assetChecksum = null,
		?array $proposedAlt = null,
		?array $proposedDescription = null,
		?array $proposedTags = null,
		?string $proposedOcrText = null,
		?string $ocrEngine = null,
		?string $provider = null,
		?string $model = null,
		bool $decorativeSuggested = false,
	) {
		$this->assetId = $assetId;
		$this->targetLocales = $targetLocales;
		$this->assetVersion = $assetVersion;
		$this->assetChecksum = $assetChecksum;
		$this->proposedAlt = $proposedAlt;
		$this->proposedDescription = $proposedDescription;
		$this->proposedTags = $proposedTags;
		$this->proposedOcrText = $proposedOcrText;
		$this->ocrEngine = $ocrEngine;
		$this->provider = $provider;
		$this->model = $model;
		$this->decorativeSuggested = $decorativeSuggested;
		$this->createdAt = new \DateTimeImmutable();
		$this->updatedAt = $this->createdAt;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getAssetId(): int|string
	{
		return $this->assetId;
	}

	public function getWorkflowInstanceId(): int|string|null
	{
		return $this->workflowInstanceId;
	}

	public function setWorkflowInstanceId(int|string|null $workflowInstanceId): static
	{
		$this->workflowInstanceId = $workflowInstanceId;
		$this->touch();

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function isPending(): bool
	{
		return self::STATUS_PENDING === $this->status;
	}

	public function markApproved(int|string|null $userId = null, ?string $reviewNotes = null): static
	{
		$this->status = self::STATUS_APPROVED;
		$this->reviewedByUserId = $userId;
		$this->reviewedAt = new \DateTimeImmutable();
		if (null !== $reviewNotes) {
			$this->reviewNotes = $reviewNotes;
		}
		$this->touch();

		return $this;
	}

	public function markRejected(int|string|null $userId = null, ?string $reviewNotes = null): static
	{
		$this->status = self::STATUS_REJECTED;
		$this->reviewedByUserId = $userId;
		$this->reviewedAt = new \DateTimeImmutable();
		if (null !== $reviewNotes) {
			$this->reviewNotes = $reviewNotes;
		}
		$this->touch();

		return $this;
	}

	public function markSuperseded(): static
	{
		$this->status = self::STATUS_SUPERSEDED;
		$this->touch();

		return $this;
	}

	public function getAssetVersion(): ?int
	{
		return $this->assetVersion;
	}

	public function getAssetChecksum(): ?string
	{
		return $this->assetChecksum;
	}

	/** @return list<string> */
	public function getTargetLocales(): array
	{
		return $this->targetLocales;
	}

	/** @return array<string,string>|null */
	public function getProposedAlt(): ?array
	{
		return $this->proposedAlt;
	}

	/** @param array<string,string>|null $proposedAlt */
	public function setProposedAlt(?array $proposedAlt): static
	{
		$this->proposedAlt = $proposedAlt;
		$this->touch();

		return $this;
	}

	/** @return array<string,string>|null */
	public function getProposedDescription(): ?array
	{
		return $this->proposedDescription;
	}

	/** @param array<string,string>|null $proposedDescription */
	public function setProposedDescription(?array $proposedDescription): static
	{
		$this->proposedDescription = $proposedDescription;
		$this->touch();

		return $this;
	}

	/** @return list<string>|null */
	public function getProposedTags(): ?array
	{
		return $this->proposedTags;
	}

	/** @param list<string>|null $proposedTags */
	public function setProposedTags(?array $proposedTags): static
	{
		$this->proposedTags = $proposedTags;
		$this->touch();

		return $this;
	}

	public function getProposedOcrText(): ?string
	{
		return $this->proposedOcrText;
	}

	public function setProposedOcrText(?string $proposedOcrText): static
	{
		$this->proposedOcrText = $proposedOcrText;
		$this->touch();

		return $this;
	}

	public function getOcrEngine(): ?string
	{
		return $this->ocrEngine;
	}

	public function getProvider(): ?string
	{
		return $this->provider;
	}

	public function getModel(): ?string
	{
		return $this->model;
	}

	public function isDecorativeSuggested(): bool
	{
		return $this->decorativeSuggested;
	}

	public function setDecorativeSuggested(bool $decorativeSuggested): static
	{
		$this->decorativeSuggested = $decorativeSuggested;
		$this->touch();

		return $this;
	}

	public function getReviewNotes(): ?string
	{
		return $this->reviewNotes;
	}

	public function setReviewNotes(?string $reviewNotes): static
	{
		$this->reviewNotes = $reviewNotes;
		$this->touch();

		return $this;
	}

	public function getReviewedByUserId(): int|string|null
	{
		return $this->reviewedByUserId;
	}

	public function getReviewedAt(): ?\DateTimeImmutable
	{
		return $this->reviewedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
