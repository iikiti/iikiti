<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_tax_classes')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_tax_class_site_code', columns: ['site_id', 'code'])]
class TaxClass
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

	#[ORM\Column(name: 'is_default', type: Types::BOOLEAN)]
	private bool $isDefault = false;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $code, string $name, bool $isDefault = false)
	{
		$this->siteId = $siteId;
		$this->code = strtolower(substr(trim($code), 0, 64));
		$this->name = substr(trim($name), 0, 191);
		$this->isDefault = $isDefault;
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

	public function getCode(): string
	{
		return $this->code;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = substr(trim($name), 0, 191);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isDefault(): bool
	{
		return $this->isDefault;
	}

	public function setIsDefault(bool $isDefault): self
	{
		$this->isDefault = $isDefault;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}
}
