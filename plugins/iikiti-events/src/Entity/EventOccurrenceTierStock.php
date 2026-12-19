<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_occurrence_tier_stock')]
#[ORM\UniqueConstraint(name: 'uniq_evt_stock_occ_tier', columns: ['occurrence_id', 'tier_id'])]
#[ORM\Index(name: 'idx_evt_stock_site_occ', columns: ['site_id', 'occurrence_id'])]
class EventOccurrenceTierStock
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'occurrence_id', type: Types::BIGINT)]
	private int $occurrenceId;

	#[ORM\Column(name: 'tier_id', type: Types::BIGINT)]
	private int $tierId;

	#[ORM\Column(name: 'capacity', type: Types::INTEGER, nullable: true)]
	private ?int $capacity;

	#[ORM\Column(name: 'reserved_count', type: Types::INTEGER)]
	private int $reservedCount = 0;

	#[ORM\Column(name: 'sold_count', type: Types::INTEGER)]
	private int $soldCount = 0;

	public function __construct(int $siteId, int $occurrenceId, int $tierId, ?int $capacity)
	{
		$this->siteId = $siteId;
		$this->occurrenceId = $occurrenceId;
		$this->tierId = $tierId;
		$this->capacity = $capacity;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getOccurrenceId(): int
	{
		return $this->occurrenceId;
	}

	public function getTierId(): int
	{
		return $this->tierId;
	}

	public function getCapacity(): ?int
	{
		return $this->capacity;
	}

	public function setCapacity(?int $capacity): self
	{
		$this->capacity = $capacity;

		return $this;
	}

	public function getReservedCount(): int
	{
		return $this->reservedCount;
	}

	public function getSoldCount(): int
	{
		return $this->soldCount;
	}

	public function getRemaining(): ?int
	{
		if (null === $this->capacity) {
			return null;
		}

		return max(0, $this->capacity - $this->reservedCount - $this->soldCount);
	}

	public function canReserve(int $quantity): bool
	{
		if ($quantity <= 0) {
			return false;
		}
		if (null === $this->capacity) {
			return true;
		}

		return ($this->reservedCount + $this->soldCount + $quantity) <= $this->capacity;
	}

	public function reserve(int $quantity): void
	{
		if (!$this->canReserve($quantity)) {
			throw new \DomainException('Insufficient ticket capacity for this tier.');
		}
		$this->reservedCount += $quantity;
	}

	public function commitFromReserved(int $quantity): void
	{
		$this->reservedCount = max(0, $this->reservedCount - $quantity);
		$this->soldCount += $quantity;
	}

	public function releaseReserved(int $quantity): void
	{
		$this->reservedCount = max(0, $this->reservedCount - $quantity);
	}

	public function releaseSold(int $quantity): void
	{
		$this->soldCount = max(0, $this->soldCount - $quantity);
	}
}
