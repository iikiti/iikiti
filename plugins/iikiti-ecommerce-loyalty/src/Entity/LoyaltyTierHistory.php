<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_loyalty_tier_history')]
#[ORM\Index(name: 'idx_ecom_loyalty_tier_hist_acc', columns: ['site_id', 'account_id', 'created_at'])]
class LoyaltyTierHistory
{
	public const string REASON_QUALIFIED = 'qualified';
	public const string REASON_UPGRADED = 'upgraded';
	public const string REASON_DOWNGRADED_GRACE_EXPIRED = 'downgraded_grace_expired';
	public const string REASON_ADMIN_RECALCULATED = 'admin_recalculated';
	public const string REASON_TIER_DEACTIVATED = 'tier_deactivated';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'account_id', type: Types::BIGINT)]
	private int $accountId;

	#[ORM\Column(name: 'from_tier_id', type: Types::BIGINT, nullable: true)]
	private ?int $fromTierId;

	#[ORM\Column(name: 'to_tier_id', type: Types::BIGINT, nullable: true)]
	private ?int $toTierId;

	#[ORM\Column(name: 'qualifying_value', type: Types::BIGINT)]
	private int $qualifyingValue;

	#[ORM\Column(type: Types::STRING, length: 48)]
	private string $reason;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $accountId,
		?int $fromTierId,
		?int $toTierId,
		int $qualifyingValue,
		string $reason,
	) {
		$this->siteId = $siteId;
		$this->accountId = $accountId;
		$this->fromTierId = $fromTierId;
		$this->toTierId = $toTierId;
		$this->qualifyingValue = $qualifyingValue;
		$this->reason = $reason;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getFromTierId(): ?int
	{
		return $this->fromTierId;
	}

	public function getToTierId(): ?int
	{
		return $this->toTierId;
	}

	public function getQualifyingValue(): int
	{
		return $this->qualifyingValue;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
