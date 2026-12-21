<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_account_type_assignments')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_account_assign_site_user', columns: ['site_id', 'user_id'])]
#[ORM\Index(name: 'idx_ecom_account_assign_type', columns: ['site_id', 'account_type_id'])]
class AccountTypeAssignment
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'account_type_id', type: Types::BIGINT)]
	private int $accountTypeId;

	#[ORM\Column(name: 'assigned_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $assignedByUserId = null;

	#[ORM\Column(name: 'assigned_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $assignedAt;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	public function __construct(
		int $siteId,
		int $userId,
		int $accountTypeId,
		?int $assignedByUserId = null,
		?\DateTimeImmutable $expiresAt = null,
	) {
		$this->siteId = $siteId;
		$this->userId = $userId;
		$this->accountTypeId = $accountTypeId;
		$this->assignedByUserId = $assignedByUserId;
		$this->assignedAt = new \DateTimeImmutable();
		$this->expiresAt = $expiresAt;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getAccountTypeId(): int
	{
		return $this->accountTypeId;
	}

	public function setAccountTypeId(int $accountTypeId): self
	{
		$this->accountTypeId = $accountTypeId;
		$this->assignedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getAssignedByUserId(): ?int
	{
		return $this->assignedByUserId;
	}

	public function setAssignedByUserId(?int $assignedByUserId): self
	{
		$this->assignedByUserId = $assignedByUserId;

		return $this;
	}

	public function getAssignedAt(): \DateTimeImmutable
	{
		return $this->assignedAt;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): self
	{
		$this->expiresAt = $expiresAt;

		return $this;
	}

	public function isActiveAt(\DateTimeImmutable $now): bool
	{
		return null === $this->expiresAt || $this->expiresAt > $now;
	}
}
