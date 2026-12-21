<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_applications')]
#[ORM\Index(name: 'idx_ecom_b2b_app_site_state', columns: ['site_id', 'state', 'created_at'])]
class B2bApplication
{
	public const string STATE_SUBMITTED = 'submitted';
	public const string STATE_UNDER_REVIEW = 'under_review';
	public const string STATE_APPROVED = 'approved';
	public const string STATE_REJECTED = 'rejected';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'applicant_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $applicantUserId = null;

	#[ORM\Column(name: 'company_name', type: Types::STRING, length: 191)]
	private string $companyName;

	#[ORM\Column(name: 'contact_name', type: Types::STRING, length: 191)]
	private string $contactName;

	#[ORM\Column(name: 'contact_email', type: Types::STRING, length: 191)]
	private string $contactEmail;

	#[ORM\Column(name: 'phone', type: Types::STRING, length: 64, nullable: true)]
	private ?string $phone = null;

	#[ORM\Column(name: 'tax_id', type: Types::STRING, length: 64, nullable: true)]
	private ?string $taxId = null;

	#[ORM\Column(name: 'business_type', type: Types::STRING, length: 120, nullable: true)]
	private ?string $businessType = null;

	#[ORM\Column(name: 'requested_account_type_id', type: Types::BIGINT, nullable: true)]
	private ?int $requestedAccountTypeId = null;

	#[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 24)]
	private string $state = self::STATE_SUBMITTED;

	#[ORM\Column(name: 'reviewed_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $reviewedByUserId = null;

	#[ORM\Column(name: 'review_note', type: Types::TEXT, nullable: true)]
	private ?string $reviewNote = null;

	#[ORM\Column(name: 'created_company_id', type: Types::BIGINT, nullable: true)]
	private ?int $createdCompanyId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $companyName,
		string $contactName,
		string $contactEmail,
		?int $applicantUserId = null,
	) {
		$this->siteId = $siteId;
		$this->companyName = substr(trim($companyName), 0, 191);
		$this->contactName = substr(trim($contactName), 0, 191);
		$this->contactEmail = strtolower(trim($contactEmail));
		$this->applicantUserId = $applicantUserId;
		$now = new \DateTimeImmutable();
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

	public function getApplicantUserId(): ?int
	{
		return $this->applicantUserId;
	}

	public function getCompanyName(): string
	{
		return $this->companyName;
	}

	public function getContactName(): string
	{
		return $this->contactName;
	}

	public function getContactEmail(): string
	{
		return $this->contactEmail;
	}

	public function getPhone(): ?string
	{
		return $this->phone;
	}

	public function setPhone(?string $phone): self
	{
		$this->phone = null !== $phone && '' !== trim($phone) ? substr(trim($phone), 0, 64) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getTaxId(): ?string
	{
		return $this->taxId;
	}

	public function setTaxId(?string $taxId): self
	{
		$this->taxId = null !== $taxId && '' !== trim($taxId) ? substr(trim($taxId), 0, 64) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getBusinessType(): ?string
	{
		return $this->businessType;
	}

	public function setBusinessType(?string $type): self
	{
		$this->businessType = null !== $type && '' !== trim($type) ? substr(trim($type), 0, 120) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getRequestedAccountTypeId(): ?int
	{
		return $this->requestedAccountTypeId;
	}

	public function setRequestedAccountTypeId(?int $id): self
	{
		$this->requestedAccountTypeId = null !== $id && $id > 0 ? $id : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getNotes(): ?string
	{
		return $this->notes;
	}

	public function setNotes(?string $notes): self
	{
		$this->notes = null !== $notes && '' !== trim($notes) ? trim($notes) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getReviewedByUserId(): ?int
	{
		return $this->reviewedByUserId;
	}

	public function setReviewedByUserId(?int $id): self
	{
		$this->reviewedByUserId = $id;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getReviewNote(): ?string
	{
		return $this->reviewNote;
	}

	public function setReviewNote(?string $note): self
	{
		$this->reviewNote = null !== $note && '' !== trim($note) ? trim($note) : null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCreatedCompanyId(): ?int
	{
		return $this->createdCompanyId;
	}

	public function setCreatedCompanyId(?int $id): self
	{
		$this->createdCompanyId = $id;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'applicantUserId' => $this->applicantUserId,
			'companyName' => $this->companyName,
			'contactName' => $this->contactName,
			'contactEmail' => $this->contactEmail,
			'phone' => $this->phone,
			'taxId' => $this->taxId,
			'businessType' => $this->businessType,
			'requestedAccountTypeId' => $this->requestedAccountTypeId,
			'notes' => $this->notes,
			'state' => $this->state,
			'reviewedByUserId' => $this->reviewedByUserId,
			'reviewNote' => $this->reviewNote,
			'createdCompanyId' => $this->createdCompanyId,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
