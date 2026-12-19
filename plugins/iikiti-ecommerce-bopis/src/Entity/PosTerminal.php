<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_pos_terminals')]
#[ORM\Index(name: 'idx_ecom_pos_term_site_loc', columns: ['site_id', 'business_location_id'])]
class PosTerminal
{
	public const STATUS_ACTIVE = 'active';
	public const STATUS_INACTIVE = 'inactive';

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

	#[ORM\Column(name: 'name', type: Types::STRING, length: 128)]
	private string $name;

	#[ORM\Column(name: 'driver_code', type: Types::STRING, length: 32)]
	private string $driverCode;

	#[ORM\Column(name: 'external_terminal_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalTerminalId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'last_seen_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastSeenAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $businessLocationId,
		int $warehouseId,
		string $name,
		string $driverCode,
		?string $externalTerminalId = null,
	) {
		$this->siteId = $siteId;
		$this->businessLocationId = $businessLocationId;
		$this->warehouseId = $warehouseId;
		$this->name = trim($name);
		$this->driverCode = trim($driverCode);
		$this->externalTerminalId = null !== $externalTerminalId && '' !== trim($externalTerminalId) ? trim($externalTerminalId) : null;
		$this->createdAt = new \DateTimeImmutable();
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

	public function getName(): string
	{
		return $this->name;
	}

	public function getDriverCode(): string
	{
		return $this->driverCode;
	}

	public function getExternalTerminalId(): ?string
	{
		return $this->externalTerminalId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function getLastSeenAt(): ?\DateTimeImmutable
	{
		return $this->lastSeenAt;
	}

	public function setLastSeenAt(?\DateTimeImmutable $lastSeenAt): self
	{
		$this->lastSeenAt = $lastSeenAt;

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'businessLocationId' => $this->getBusinessLocationId(),
			'warehouseId' => $this->getWarehouseId(),
			'name' => $this->getName(),
			'driverCode' => $this->getDriverCode(),
			'externalTerminalId' => $this->getExternalTerminalId(),
			'status' => $this->getStatus(),
			'lastSeenAt' => $this->lastSeenAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
