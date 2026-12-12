<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestRepository;

#[ORM\Entity(repositoryClass: DsarRequestRepository::class)]
#[ORM\Table(name: 'dsar_requests')]
class DsarRequest
{
	public const string TYPE_ACCESS = 'access';
	public const string TYPE_PORTABILITY = 'portability';
	public const string TYPE_ERASURE = 'erasure';

	public const string CHANNEL_ADMIN = 'admin';
	public const string CHANNEL_SELF_SERVICE = 'self_service';
	public const string CHANNEL_PUBLIC_EMAIL = 'public_email';

	public const string STATUS_PENDING_VERIFICATION = 'pending_verification';
	public const string STATUS_VERIFIED = 'verified';
	public const string STATUS_AWAITING_APPROVAL = 'awaiting_approval';
	public const string STATUS_IN_PROGRESS = 'in_progress';
	public const string STATUS_COMPLETED = 'completed';
	public const string STATUS_COMPLETED_WITH_EXCEPTIONS = 'completed_with_exceptions';
	public const string STATUS_REJECTED = 'rejected';
	public const string STATUS_FAILED = 'failed';
	public const string STATUS_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId = 0;

	#[ORM\Column(name: 'request_uuid', type: Types::STRING, length: 36, unique: true)]
	private string $requestUuid;

	#[ORM\Column(name: 'request_type', type: Types::STRING, length: 24)]
	private string $requestType;

	#[ORM\Column(name: 'intake_channel', type: Types::STRING, length: 24)]
	private string $intakeChannel;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $status = self::STATUS_PENDING_VERIFICATION;

	#[ORM\Column(name: 'subject_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $subjectUserId = null;

	#[ORM\Column(name: 'subject_email_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $subjectEmailHash = null;

	#[ORM\Column(name: 'subject_email_hash_key_id', type: Types::STRING, length: 64, nullable: true)]
	private ?string $subjectEmailHashKeyId = null;

	#[ORM\Column(name: 'subject_email_encrypted', type: Types::TEXT, nullable: true)]
	private ?string $subjectEmailEncrypted = null;

	#[ORM\Column(name: 'subject_email_key_id', type: Types::STRING, length: 64, nullable: true)]
	private ?string $subjectEmailKeyId = null;

	#[ORM\Column(name: 'subject_id', type: Types::STRING, length: 128, nullable: true)]
	private ?string $subjectId = null;

	#[ORM\Column(name: 'erasure_strategy', type: Types::STRING, length: 24)]
	private string $erasureStrategy = 'anonymize';

	#[ORM\Column(name: 'legal_hold_override', type: Types::BOOLEAN)]
	private bool $legalHoldOverride = false;

	#[ORM\Column(name: 'requester_note', type: Types::TEXT, nullable: true)]
	private ?string $requesterNote = null;

	#[ORM\Column(name: 'verification_token_hash', type: Types::STRING, length: 64, unique: true, nullable: true)]
	private ?string $verificationTokenHash = null;

	#[ORM\Column(name: 'verification_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $verificationExpiresAt = null;

	#[ORM\Column(name: 'verified_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $verifiedAt = null;

	#[ORM\Column(name: 'due_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $dueAt;

	#[ORM\Column(name: 'approved_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $approvedByUserId = null;

	#[ORM\Column(name: 'approved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $approvedAt = null;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	#[ORM\Column(name: 'export_artifact_path', type: Types::STRING, length: 255, nullable: true)]
	private ?string $exportArtifactPath = null;

	#[ORM\Column(name: 'export_sha256', type: Types::STRING, length: 64, nullable: true)]
	private ?string $exportSha256 = null;

	#[ORM\Column(name: 'export_size_bytes', type: Types::BIGINT, nullable: true)]
	private int|string|null $exportSizeBytes = null;

	#[ORM\Column(name: 'export_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $exportExpiresAt = null;

	#[ORM\Column(name: 'export_download_token_hash', type: Types::STRING, length: 64, unique: true, nullable: true)]
	private ?string $exportDownloadTokenHash = null;

	#[ORM\Column(name: 'export_download_count', type: Types::INTEGER)]
	private int $exportDownloadCount = 0;

	#[ORM\Column(name: 'proof_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $proofHash = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'proof_json', type: Types::JSON, nullable: true)]
	private ?array $proofJson = null;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $createdByUserId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		string $requestUuid,
		int $siteId,
		string $requestType,
		string $intakeChannel,
		\DateTimeImmutable $dueAt,
	) {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->requestUuid = $requestUuid;
		$this->siteId = $siteId;
		$this->requestType = $requestType;
		$this->intakeChannel = $intakeChannel;
		$this->dueAt = $dueAt;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getRequestUuid(): string
	{
		return $this->requestUuid;
	}

	public function getRequestType(): string
	{
		return $this->requestType;
	}

	public function getIntakeChannel(): string
	{
		return $this->intakeChannel;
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

	public function getSubjectUserId(): ?int
	{
		return null !== $this->subjectUserId ? (int) $this->subjectUserId : null;
	}

	public function setSubjectUserId(?int $subjectUserId): self
	{
		$this->subjectUserId = $subjectUserId;
		$this->touch();

		return $this;
	}

	public function getSubjectEmailHash(): ?string
	{
		return $this->subjectEmailHash;
	}

	public function setSubjectEmailHash(?string $hash, ?string $keyId = null): self
	{
		$this->subjectEmailHash = $hash;
		$this->subjectEmailHashKeyId = $keyId;
		$this->touch();

		return $this;
	}

	public function getSubjectEmailHashKeyId(): ?string
	{
		return $this->subjectEmailHashKeyId;
	}

	public function getSubjectEmailEncrypted(): ?string
	{
		return $this->subjectEmailEncrypted;
	}

	public function getSubjectEmailKeyId(): ?string
	{
		return $this->subjectEmailKeyId;
	}

	public function setSubjectEmailEncrypted(?string $encrypted, ?string $keyId = null): self
	{
		$this->subjectEmailEncrypted = $encrypted;
		$this->subjectEmailKeyId = $keyId;
		$this->touch();

		return $this;
	}

	public function getSubjectId(): ?string
	{
		return $this->subjectId;
	}

	public function setSubjectId(?string $subjectId): self
	{
		$this->subjectId = $subjectId;
		$this->touch();

		return $this;
	}

	public function getErasureStrategy(): string
	{
		return $this->erasureStrategy;
	}

	public function setErasureStrategy(string $erasureStrategy): self
	{
		$this->erasureStrategy = $erasureStrategy;
		$this->touch();

		return $this;
	}

	public function isLegalHoldOverride(): bool
	{
		return $this->legalHoldOverride;
	}

	public function setLegalHoldOverride(bool $legalHoldOverride): self
	{
		$this->legalHoldOverride = $legalHoldOverride;
		$this->touch();

		return $this;
	}

	public function getRequesterNote(): ?string
	{
		return $this->requesterNote;
	}

	public function setRequesterNote(?string $requesterNote): self
	{
		$this->requesterNote = $requesterNote;
		$this->touch();

		return $this;
	}

	public function getVerificationTokenHash(): ?string
	{
		return $this->verificationTokenHash;
	}

	public function setVerificationToken(?string $hash, ?\DateTimeImmutable $expiresAt): self
	{
		$this->verificationTokenHash = $hash;
		$this->verificationExpiresAt = $expiresAt;
		$this->touch();

		return $this;
	}

	public function getVerificationExpiresAt(): ?\DateTimeImmutable
	{
		return $this->verificationExpiresAt;
	}

	public function getVerifiedAt(): ?\DateTimeImmutable
	{
		return $this->verifiedAt;
	}

	public function setVerifiedAt(?\DateTimeImmutable $verifiedAt): self
	{
		$this->verifiedAt = $verifiedAt;
		$this->touch();

		return $this;
	}

	public function getDueAt(): \DateTimeImmutable
	{
		return $this->dueAt;
	}

	public function getApprovedByUserId(): ?int
	{
		return null !== $this->approvedByUserId ? (int) $this->approvedByUserId : null;
	}

	public function getApprovedAt(): ?\DateTimeImmutable
	{
		return $this->approvedAt;
	}

	public function markApproved(int $userId): self
	{
		$this->approvedByUserId = $userId;
		$this->approvedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->touch();

		return $this;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	public function setCompletedAt(?\DateTimeImmutable $completedAt): self
	{
		$this->completedAt = $completedAt;
		$this->touch();

		return $this;
	}

	public function getExportArtifactPath(): ?string
	{
		return $this->exportArtifactPath;
	}

	public function getExportSha256(): ?string
	{
		return $this->exportSha256;
	}

	public function getExportSizeBytes(): ?int
	{
		return null !== $this->exportSizeBytes ? (int) $this->exportSizeBytes : null;
	}

	public function getExportExpiresAt(): ?\DateTimeImmutable
	{
		return $this->exportExpiresAt;
	}

	public function setExportArtifact(
		?string $relativePath,
		?string $sha256,
		?int $sizeBytes,
		?\DateTimeImmutable $expiresAt,
	): self {
		$this->exportArtifactPath = $relativePath;
		$this->exportSha256 = $sha256;
		$this->exportSizeBytes = $sizeBytes;
		$this->exportExpiresAt = $expiresAt;
		$this->touch();

		return $this;
	}

	public function getExportDownloadTokenHash(): ?string
	{
		return $this->exportDownloadTokenHash;
	}

	public function setExportDownloadTokenHash(?string $hash): self
	{
		$this->exportDownloadTokenHash = $hash;
		$this->touch();

		return $this;
	}

	public function getExportDownloadCount(): int
	{
		return $this->exportDownloadCount;
	}

	public function incrementExportDownloadCount(): self
	{
		++$this->exportDownloadCount;
		$this->touch();

		return $this;
	}

	public function getProofHash(): ?string
	{
		return $this->proofHash;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getProofJson(): ?array
	{
		return $this->proofJson;
	}

	/**
	 * @param array<string, mixed>|null $proofJson
	 */
	public function setProof(?string $proofHash, ?array $proofJson): self
	{
		$this->proofHash = $proofHash;
		$this->proofJson = $proofJson;
		$this->touch();

		return $this;
	}

	public function getCreatedByUserId(): ?int
	{
		return null !== $this->createdByUserId ? (int) $this->createdByUserId : null;
	}

	public function setCreatedByUserId(?int $createdByUserId): self
	{
		$this->createdByUserId = $createdByUserId;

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

	/**
	 * Zero-PII summary representation for admin/self-service API responses.
	 *
	 * @return array<string, mixed>
	 */
	public function toSummaryArray(): array
	{
		return [
			'id' => $this->getId(),
			'requestUuid' => $this->requestUuid,
			'siteId' => $this->getSiteId(),
			'requestType' => $this->requestType,
			'intakeChannel' => $this->intakeChannel,
			'status' => $this->status,
			'subjectUserId' => $this->getSubjectUserId(),
			'subjectEmailHash' => null !== $this->subjectEmailHash ? substr($this->subjectEmailHash, 0, 12).'...' : null,
			'erasureStrategy' => $this->erasureStrategy,
			'legalHoldOverride' => $this->legalHoldOverride,
			'dueAt' => $this->dueAt->format(\DateTimeInterface::ATOM),
			'verifiedAt' => $this->verifiedAt?->format(\DateTimeInterface::ATOM),
			'approvedAt' => $this->approvedAt?->format(\DateTimeInterface::ATOM),
			'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
			'hasExport' => null !== $this->exportArtifactPath,
			'exportSha256' => $this->exportSha256,
			'exportSizeBytes' => $this->getExportSizeBytes(),
			'exportExpiresAt' => $this->exportExpiresAt?->format(\DateTimeInterface::ATOM),
			'exportDownloadCount' => $this->exportDownloadCount,
			'proofHash' => $this->proofHash,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
