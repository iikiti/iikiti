<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_loyalty_lot_consumptions')]
#[ORM\Index(name: 'idx_ecom_loyalty_cons_debit', columns: ['debit_ledger_id'])]
#[ORM\Index(name: 'idx_ecom_loyalty_cons_earn', columns: ['earn_ledger_id'])]
class LoyaltyLotConsumption
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'debit_ledger_id', type: Types::BIGINT)]
	private int $debitLedgerId;

	#[ORM\Column(name: 'earn_ledger_id', type: Types::BIGINT)]
	private int $earnLedgerId;

	#[ORM\Column(name: 'consumed_points', type: Types::BIGINT)]
	private int $consumedPoints;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, int $debitLedgerId, int $earnLedgerId, int $consumedPoints)
	{
		$this->siteId = $siteId;
		$this->debitLedgerId = $debitLedgerId;
		$this->earnLedgerId = $earnLedgerId;
		$this->consumedPoints = $consumedPoints;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getDebitLedgerId(): int
	{
		return $this->debitLedgerId;
	}

	public function getEarnLedgerId(): int
	{
		return $this->earnLedgerId;
	}

	public function getConsumedPoints(): int
	{
		return $this->consumedPoints;
	}
}
