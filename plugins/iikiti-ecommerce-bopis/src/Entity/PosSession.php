<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_pos_sessions')]
#[ORM\Index(name: 'idx_ecom_pos_sess_site_loc_status', columns: ['site_id', 'business_location_id', 'status'])]
class PosSession
{
	public const STATUS_OPEN = 'open';
	public const STATUS_CLOSED = 'closed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'business_location_id', type: Types::BIGINT)]
	private int $businessLocationId;

	#[ORM\Column(name: 'warehouse_id', type: Types::BIGINT)]
	private int $warehouseId;

	#[ORM\Column(name: 'terminal_id', type: Types::BIGINT, nullable: true)]
	private ?int $terminalId = null;

	#[ORM\Column(name: 'opened_by_user_id', type: Types::BIGINT)]
	private int $openedByUserId;

	#[ORM\Column(name: 'closed_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $closedByUserId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_OPEN;

	#[ORM\Column(name: 'opening_cash_minor', type: Types::BIGINT)]
	private int $openingCashMinor;

	#[ORM\Column(name: 'expected_cash_minor', type: Types::BIGINT)]
	private int $expectedCashMinor;

	#[ORM\Column(name: 'counted_cash_minor', type: Types::BIGINT, nullable: true)]
	private ?int $countedCashMinor = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'opened_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $openedAt;

	#[ORM\Column(name: 'closed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $closedAt = null;

	#[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	public function __construct(
		int $siteId,
		int $businessLocationId,
		int $warehouseId,
		int $openedByUserId,
		int $openingCashMinor,
		string $currencyCode,
		?int $terminalId = null,
	) {
		$this->siteId = $siteId;
		$this->businessLocationId = $businessLocationId;
		$this->warehouseId = $warehouseId;
		$this->openedByUserId = $openedByUserId;
		$this->openingCashMinor = max(0, $openingCashMinor);
		$this->expectedCashMinor = $this->openingCashMinor;
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->terminalId = $terminalId;
		$this->openedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getBusinessLocationId(): int
	{
		return (int) $this->businessLocationId;
	}

	public function getWarehouseId(): int
	{
		return (int) $this->warehouseId;
	}

	public function getTerminalId(): ?int
	{
		return null !== $this->terminalId ? (int) $this->terminalId : null;
	}

	public function getOpenedByUserId(): int
	{
		return (int) $this->openedByUserId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getOpeningCashMinor(): int
	{
		return (int) $this->openingCashMinor;
	}

	public function getExpectedCashMinor(): int
	{
		return (int) $this->expectedCashMinor;
	}

	public function addExpectedCashMinor(int $deltaMinor): self
	{
		$this->expectedCashMinor += $deltaMinor;

		return $this;
	}

	public function getCountedCashMinor(): ?int
	{
		return null !== $this->countedCashMinor ? (int) $this->countedCashMinor : null;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function close(int $closedByUserId, int $countedCashMinor, ?string $notes = null): self
	{
		$this->status = self::STATUS_CLOSED;
		$this->closedByUserId = $closedByUserId;
		$this->countedCashMinor = max(0, $countedCashMinor);
		$this->closedAt = new \DateTimeImmutable();
		$this->notes = $notes;

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'businessLocationId' => $this->getBusinessLocationId(),
			'warehouseId' => $this->getWarehouseId(),
			'terminalId' => $this->getTerminalId(),
			'openedByUserId' => $this->getOpenedByUserId(),
			'closedByUserId' => null !== $this->closedByUserId ? (int) $this->closedByUserId : null,
			'status' => $this->status,
			'openingCashMinor' => $this->getOpeningCashMinor(),
			'expectedCashMinor' => $this->getExpectedCashMinor(),
			'countedCashMinor' => $this->getCountedCashMinor(),
			'varianceMinor' => null !== $this->countedCashMinor ? ((int) $this->countedCashMinor - (int) $this->expectedCashMinor) : null,
			'currencyCode' => $this->currencyCode,
			'openedAt' => $this->openedAt->format(\DateTimeInterface::ATOM),
			'closedAt' => $this->closedAt?->format(\DateTimeInterface::ATOM),
			'notes' => $this->notes,
		];
	}
}
