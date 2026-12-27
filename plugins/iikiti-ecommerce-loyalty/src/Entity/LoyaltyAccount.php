<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_loyalty_accounts')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_loyalty_acc_site_user', columns: ['site_id', 'user_id'])]
#[ORM\Index(name: 'idx_ecom_loyalty_acc_birthday', columns: ['site_id', 'birth_month', 'birth_day'])]
class LoyaltyAccount
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	/** Signed balance; may go negative on refund clawback until recouped by future earns. */
	#[ORM\Column(name: 'balance_points', type: Types::BIGINT)]
	private int $balancePoints = 0;

	#[ORM\Column(name: 'lifetime_earned_points', type: Types::BIGINT)]
	private int $lifetimeEarnedPoints = 0;

	#[ORM\Column(name: 'lifetime_redeemed_points', type: Types::BIGINT)]
	private int $lifetimeRedeemedPoints = 0;

	#[ORM\Column(name: 'current_tier_id', type: Types::BIGINT, nullable: true)]
	private ?int $currentTierId = null;

	#[ORM\Column(name: 'tier_qualified_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $tierQualifiedAt = null;

	#[ORM\Column(name: 'tier_grace_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $tierGraceUntil = null;

	#[ORM\Column(name: 'birth_month', type: Types::SMALLINT, nullable: true)]
	private ?int $birthMonth = null;

	#[ORM\Column(name: 'birth_day', type: Types::SMALLINT, nullable: true)]
	private ?int $birthDay = null;

	#[ORM\Column(name: 'birthday_locked_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $birthdayLockedUntil = null;

	#[ORM\Column(name: 'birthday_last_awarded_year', type: Types::SMALLINT, nullable: true)]
	private ?int $birthdayLastAwardedYear = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $userId)
	{
		$this->siteId = $siteId;
		$this->userId = $userId;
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

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getBalancePoints(): int
	{
		return $this->balancePoints;
	}

	public function applyDelta(int $deltaPoints, bool $countAsEarned = false, bool $countAsRedeemed = false): void
	{
		$this->balancePoints += $deltaPoints;
		if ($countAsEarned && $deltaPoints > 0) {
			$this->lifetimeEarnedPoints += $deltaPoints;
		}
		if ($countAsRedeemed && $deltaPoints < 0) {
			$this->lifetimeRedeemedPoints += abs($deltaPoints);
		}
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getLifetimeEarnedPoints(): int
	{
		return $this->lifetimeEarnedPoints;
	}

	public function getLifetimeRedeemedPoints(): int
	{
		return $this->lifetimeRedeemedPoints;
	}

	public function getCurrentTierId(): ?int
	{
		return $this->currentTierId;
	}

	public function setCurrentTierId(?int $currentTierId): self
	{
		$this->currentTierId = $currentTierId;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getTierQualifiedAt(): ?\DateTimeImmutable
	{
		return $this->tierQualifiedAt;
	}

	public function setTierQualifiedAt(?\DateTimeImmutable $tierQualifiedAt): self
	{
		$this->tierQualifiedAt = $tierQualifiedAt;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getTierGraceUntil(): ?\DateTimeImmutable
	{
		return $this->tierGraceUntil;
	}

	public function setTierGraceUntil(?\DateTimeImmutable $tierGraceUntil): self
	{
		$this->tierGraceUntil = $tierGraceUntil;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getBirthMonth(): ?int
	{
		return $this->birthMonth;
	}

	public function getBirthDay(): ?int
	{
		return $this->birthDay;
	}

	public function getBirthdayLockedUntil(): ?\DateTimeImmutable
	{
		return $this->birthdayLockedUntil;
	}

	public function getBirthdayLastAwardedYear(): ?int
	{
		return $this->birthdayLastAwardedYear;
	}

	public function setBirthday(int $month, int $day, \DateTimeImmutable $lockedUntil): self
	{
		$this->birthMonth = $month;
		$this->birthDay = $day;
		$this->birthdayLockedUntil = $lockedUntil;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function clearBirthday(): self
	{
		$this->birthMonth = null;
		$this->birthDay = null;
		$this->birthdayLockedUntil = null;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function markBirthdayAwarded(int $year): self
	{
		$this->birthdayLastAwardedYear = $year;
		$this->updatedAt = new \DateTimeImmutable();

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

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
