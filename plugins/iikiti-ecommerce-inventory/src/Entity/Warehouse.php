<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_warehouses')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_warehouse_site_code', columns: ['site_id', 'code'])]
class Warehouse
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 64)]
	private string $code;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 0;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'contact_email', type: Types::STRING, length: 191, nullable: true)]
	private ?string $contactEmail = null;

	#[ORM\Column(name: 'contact_phone', type: Types::STRING, length: 64, nullable: true)]
	private ?string $contactPhone = null;

	#[ORM\Column(name: 'business_location_id', type: Types::BIGINT, nullable: true)]
	private ?int $businessLocationId = null;

	public function __construct(int $siteId, string $code, string $name)
	{
		$this->siteId = $siteId;
		$this->code = strtoupper(trim($code));
		$this->name = trim($name);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = $priority;

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function getContactEmail(): ?string
	{
		return $this->contactEmail;
	}

	public function setContactEmail(?string $email): self
	{
		$this->contactEmail = $email;

		return $this;
	}

	public function getContactPhone(): ?string
	{
		return $this->contactPhone;
	}

	public function setContactPhone(?string $phone): self
	{
		$this->contactPhone = $phone;

		return $this;
	}

	public function getBusinessLocationId(): ?int
	{
		return $this->businessLocationId;
	}

	public function setBusinessLocationId(?int $businessLocationId): self
	{
		$this->businessLocationId = null !== $businessLocationId && $businessLocationId > 0 ? $businessLocationId : null;

		return $this;
	}
}
