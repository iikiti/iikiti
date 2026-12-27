<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Directory\Repository\DirectorySubmissionLinkRepository;

#[ORM\Entity(repositoryClass: DirectorySubmissionLinkRepository::class)]
#[ORM\Table(name: 'directory_submission_links')]
class DirectorySubmissionLink
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'profile_id', type: Types::BIGINT)]
	private int $profileId;

	#[ORM\Column(name: 'form_submission_id', type: Types::BIGINT, nullable: true)]
	private ?int $formSubmissionId = null;

	#[ORM\Column(name: 'entry_id', type: Types::BIGINT)]
	private int $entryId;

	#[ORM\Column(name: 'submitter_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $submitterUserId = null;

	#[ORM\Column(name: 'submitter_email_hash', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $submitterEmailHash = null;

	#[ORM\Column(name: 'submitter_email_key_id', type: Types::STRING, length: 64, nullable: true)]
	private ?string $submitterEmailKeyId = null;

	#[ORM\Column(name: 'submitter_email_encrypted', type: Types::TEXT, nullable: true)]
	private ?string $submitterEmailEncrypted = null;

	/** @var array<string,mixed>|null */
	#[ORM\Column(name: 'pending_edit_payload', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $pendingEditPayload = null;

	#[ORM\Column(name: 'pending_edit_submitted_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $pendingEditSubmittedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $profileId, int $entryId, ?int $formSubmissionId = null, ?int $submitterUserId = null)
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->profileId = $profileId;
		$this->entryId = $entryId;
		$this->formSubmissionId = $formSubmissionId;
		$this->submitterUserId = $submitterUserId;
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

	public function getProfileId(): int
	{
		return $this->profileId;
	}

	public function getFormSubmissionId(): ?int
	{
		return $this->formSubmissionId;
	}

	public function getEntryId(): int
	{
		return $this->entryId;
	}

	public function getSubmitterUserId(): ?int
	{
		return $this->submitterUserId;
	}

	public function getSubmitterEmailHash(): ?string
	{
		return $this->submitterEmailHash;
	}

	public function setSubmitterEmailHash(?string $hash): self
	{
		$this->submitterEmailHash = $hash;
		$this->touch();

		return $this;
	}

	public function getSubmitterEmailKeyId(): ?string
	{
		return $this->submitterEmailKeyId;
	}

	public function setSubmitterEmailKeyId(?string $keyId): self
	{
		$this->submitterEmailKeyId = $keyId;
		$this->touch();

		return $this;
	}

	public function getSubmitterEmailEncrypted(): ?string
	{
		return $this->submitterEmailEncrypted;
	}

	public function setSubmitterEmailEncrypted(?string $encrypted): self
	{
		$this->submitterEmailEncrypted = $encrypted;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed>|null */
	public function getPendingEditPayload(): ?array
	{
		return $this->pendingEditPayload;
	}

	/** @param array<string,mixed>|null $payload */
	public function setPendingEditPayload(?array $payload): self
	{
		$this->pendingEditPayload = $payload;
		$this->pendingEditSubmittedAt = null !== $payload ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : null;
		$this->touch();

		return $this;
	}

	public function getPendingEditSubmittedAt(): ?\DateTimeImmutable
	{
		return $this->pendingEditSubmittedAt;
	}

	public function hasPendingEdit(): bool
	{
		return null !== $this->pendingEditPayload;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'profileId' => $this->profileId,
			'formSubmissionId' => $this->formSubmissionId,
			'entryId' => $this->entryId,
			'submitterUserId' => $this->submitterUserId,
			'hasPendingEdit' => $this->hasPendingEdit(),
			'pendingEditPayload' => $this->pendingEditPayload,
			'pendingEditSubmittedAt' => $this->pendingEditSubmittedAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
