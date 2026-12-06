<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCore\Repository\CurrencyRepository;

#[ORM\Entity(repositoryClass: CurrencyRepository::class)]
#[ORM\Table(name: 'ecommerce_currencies')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_currency_site_code', columns: ['site_id', 'code'])]
class Currency
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 3)]
	private string $code;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'is_default', type: Types::BOOLEAN)]
	private bool $isDefault = false;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, string $code)
	{
		$this->siteId = $siteId;
		$this->code = strtoupper(trim($code));
		$this->createdAt = new \DateTimeImmutable();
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

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function isDefault(): bool
	{
		return $this->isDefault;
	}

	public function setIsDefault(bool $isDefault): self
	{
		$this->isDefault = $isDefault;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
