<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Forms\Repository\FormDraftRepository;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: FormDraftRepository::class)]
#[ORM\Table(name: 'form_drafts')]
#[ORM\UniqueConstraint(name: 'uniq_form_drafts_site_token', columns: ['site_id', 'token_hash'])]
#[ORM\Index(name: 'idx_form_drafts_site_form_status', columns: ['site_id', 'form_id', 'status'])]
#[ORM\Index(name: 'idx_form_drafts_expires_at', columns: ['expires_at'])]
#[ORM\Index(name: 'idx_form_drafts_email_hash', columns: ['site_id', 'recipient_email_hash'])]
#[ORM\Index(name: 'idx_form_drafts_completed_sub', columns: ['completed_submission_id'], options: ['where' => '(completed_submission_id IS NOT NULL)'])]
class FormDraft
{
	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_COMPLETED = 'completed';
	public const string STATUS_EXPIRED = 'expired';
	public const string STATUS_REVOKED = 'revoked';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'form_id', type: Types::BIGINT)]
	private int $formId;

	#[ORM\Column(name: 'draft_uuid', type: Types::STRING, length: 48, unique: true)]
	private string $draftUuid;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $tokenHash;

	#[ORM\Column(name: 'recipient_email_hash', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $recipientEmailHash = null;

	#[ORM\Column(name: 'recipient_email', type: Types::STRING, length: 320, nullable: true)]
	private ?string $recipientEmail = null;

	/** @var array<string, mixed> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $payload = [];

	#[ORM\Column(name: 'pipeline_slug', type: Types::STRING, length: 120, nullable: true)]
	private ?string $pipelineSlug = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'pipeline_state', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $pipelineState = null;

	#[ORM\Column(name: 'pipeline_policy_fingerprint', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $pipelinePolicyFingerprint = null;

	#[ORM\Column(name: 'current_step', type: Types::STRING, length: 120, nullable: true)]
	private ?string $currentStep = null;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'resumed_count', type: Types::INTEGER)]
	private int $resumedCount = 0;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'completed_submission_id', type: Types::BIGINT, nullable: true)]
	private ?int $completedSubmissionId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		int $siteId,
		int $formId,
		string $tokenHash,
		array $payload,
		\DateTimeImmutable $expiresAt,
	) {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->formId = $formId;
		$this->draftUuid = 'drf_'.Uuid::v7()->toRfc4122();
		$this->tokenHash = $tokenHash;
		$this->payload = $payload;
		$this->expiresAt = $expiresAt;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getFormId(): int
	{
		return $this->formId;
	}

	public function getDraftUuid(): string
	{
		return $this->draftUuid;
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function setTokenHash(string $tokenHash): self
	{
		$this->tokenHash = $tokenHash;
		$this->touch();

		return $this;
	}

	public function getRecipientEmailHash(): ?string
	{
		return $this->recipientEmailHash;
	}

	public function setRecipientEmail(?string $email, ?string $emailHash): self
	{
		$this->recipientEmail = $email;
		$this->recipientEmailHash = $emailHash;
		$this->touch();

		return $this;
	}

	public function getRecipientEmail(): ?string
	{
		return $this->recipientEmail;
	}

	/** @return array<string, mixed> */
	public function getPayload(): array
	{
		return $this->payload;
	}

	/** @param array<string, mixed> $payload */
	public function setPayload(array $payload): self
	{
		$this->payload = $payload;
		$this->touch();

		return $this;
	}

	public function getPipelineSlug(): ?string
	{
		return $this->pipelineSlug;
	}

	/** @return array<string, mixed>|null */
	public function getPipelineState(): ?array
	{
		return $this->pipelineState;
	}

	public function getPipelinePolicyFingerprint(): ?string
	{
		return $this->pipelinePolicyFingerprint;
	}

	/** @param array<string, mixed>|null $pipelineState */
	public function setPipelineSnapshot(?string $slug, ?array $pipelineState, ?string $policyFingerprint): self
	{
		$this->pipelineSlug = $slug;
		$this->pipelineState = $pipelineState;
		$this->pipelinePolicyFingerprint = $policyFingerprint;
		$this->touch();

		return $this;
	}

	public function getCurrentStep(): ?string
	{
		return $this->currentStep;
	}

	public function setCurrentStep(?string $currentStep): self
	{
		$this->currentStep = $currentStep;
		$this->touch();

		return $this;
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

	public function getResumedCount(): int
	{
		return $this->resumedCount;
	}

	public function incrementResumedCount(): self
	{
		++$this->resumedCount;
		$this->touch();

		return $this;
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

	public function isExpired(?\DateTimeImmutable $now = null): bool
	{
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this->expiresAt <= $now;
	}

	public function getCompletedSubmissionId(): ?int
	{
		return $this->completedSubmissionId;
	}

	public function markCompleted(int $submissionId, string $invalidatedTokenHash): self
	{
		$this->status = self::STATUS_COMPLETED;
		$this->completedSubmissionId = $submissionId;
		$this->tokenHash = $invalidatedTokenHash;
		$this->pipelineState = null;
		$this->touch();

		return $this;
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
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
