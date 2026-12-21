<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_company_members')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_member_site_user', columns: ['site_id', 'user_id'])]
#[ORM\Index(name: 'idx_ecom_b2b_member_company_role', columns: ['company_id', 'role', 'status'])]
class B2bCompanyMember
{
	public const string ROLE_ADMIN = 'admin';
	public const string ROLE_APPROVER = 'approver';
	public const string ROLE_BUYER = 'buyer';
	public const string ROLE_FINANCE = 'finance';

	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_INVITED = 'invited';
	public const string STATUS_DISABLED = 'disabled';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'company_id', type: Types::BIGINT)]
	private int $companyId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'role', type: Types::STRING, length: 24)]
	private string $role = self::ROLE_BUYER;

	#[ORM\Column(name: 'spending_limit_per_order_minor', type: Types::BIGINT, nullable: true)]
	private ?int $spendingLimitPerOrderMinor = null;

	#[ORM\Column(name: 'approval_threshold_minor', type: Types::BIGINT, nullable: true)]
	private ?int $approvalThresholdMinor = null;

	#[ORM\Column(name: 'monthly_spending_limit_minor', type: Types::BIGINT, nullable: true)]
	private ?int $monthlySpendingLimitMinor = null;

	#[ORM\Column(name: 'can_place_po', type: Types::BOOLEAN)]
	private bool $canPlacePo = true;

	#[ORM\Column(name: 'can_request_quote', type: Types::BOOLEAN)]
	private bool $canRequestQuote = true;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $companyId, int $userId, string $role = self::ROLE_BUYER)
	{
		$this->siteId = $siteId;
		$this->companyId = $companyId;
		$this->userId = $userId;
		$this->setRole($role);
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

	public function getCompanyId(): int
	{
		return $this->companyId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getRole(): string
	{
		return $this->role;
	}

	public function setRole(string $role): self
	{
		if (!in_array($role, [self::ROLE_ADMIN, self::ROLE_APPROVER, self::ROLE_BUYER, self::ROLE_FINANCE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid member role "%s".', $role));
		}
		$this->role = $role;
		$this->touch();

		return $this;
	}

	public function getSpendingLimitPerOrderMinor(): ?int
	{
		return $this->spendingLimitPerOrderMinor;
	}

	public function setSpendingLimitPerOrderMinor(?int $limit): self
	{
		$this->spendingLimitPerOrderMinor = null !== $limit ? max(0, $limit) : null;
		$this->touch();

		return $this;
	}

	public function getApprovalThresholdMinor(): ?int
	{
		return $this->approvalThresholdMinor;
	}

	public function setApprovalThresholdMinor(?int $threshold): self
	{
		$this->approvalThresholdMinor = null !== $threshold ? max(0, $threshold) : null;
		$this->touch();

		return $this;
	}

	public function getMonthlySpendingLimitMinor(): ?int
	{
		return $this->monthlySpendingLimitMinor;
	}

	public function setMonthlySpendingLimitMinor(?int $limit): self
	{
		$this->monthlySpendingLimitMinor = null !== $limit ? max(0, $limit) : null;
		$this->touch();

		return $this;
	}

	public function isCanPlacePo(): bool
	{
		return $this->canPlacePo;
	}

	public function setCanPlacePo(bool $can): self
	{
		$this->canPlacePo = $can;
		$this->touch();

		return $this;
	}

	public function isCanRequestQuote(): bool
	{
		return $this->canRequestQuote;
	}

	public function setCanRequestQuote(bool $can): self
	{
		$this->canRequestQuote = $can;
		$this->touch();

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_INVITED, self::STATUS_DISABLED], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid member status "%s".', $status));
		}
		$this->status = $status;
		$this->touch();

		return $this;
	}

	public function isActive(): bool
	{
		return self::STATUS_ACTIVE === $this->status;
	}

	public function canApprovePurchases(): bool
	{
		return $this->isActive() && in_array($this->role, [self::ROLE_ADMIN, self::ROLE_APPROVER], true);
	}

	public function isAdmin(): bool
	{
		return $this->isActive() && self::ROLE_ADMIN === $this->role;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'companyId' => $this->companyId,
			'userId' => $this->userId,
			'role' => $this->role,
			'spendingLimitPerOrderMinor' => $this->spendingLimitPerOrderMinor,
			'approvalThresholdMinor' => $this->approvalThresholdMinor,
			'monthlySpendingLimitMinor' => $this->monthlySpendingLimitMinor,
			'canPlacePo' => $this->canPlacePo,
			'canRequestQuote' => $this->canRequestQuote,
			'status' => $this->status,
		];
	}
}
