<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCore\Repository\ExchangeRateRepository;

#[ORM\Entity(repositoryClass: ExchangeRateRepository::class)]
#[ORM\Table(name: 'ecommerce_exchange_rates')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_exchange_rate_pair', columns: ['site_id', 'base_currency', 'target_currency'])]
class ExchangeRate
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'base_currency', type: Types::STRING, length: 3)]
	private string $baseCurrency;

	#[ORM\Column(name: 'target_currency', type: Types::STRING, length: 3)]
	private string $targetCurrency;

	#[ORM\Column(name: 'rate', type: Types::DECIMAL, precision: 18, scale: 8)]
	private string $rate;

	#[ORM\Column(name: 'source', type: Types::STRING, length: 64)]
	private string $source = 'manual';

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $baseCurrency, string $targetCurrency, string $rate, string $source = 'manual')
	{
		$this->siteId = $siteId;
		$this->baseCurrency = strtoupper(trim($baseCurrency));
		$this->targetCurrency = strtoupper(trim($targetCurrency));
		$this->rate = $rate;
		$this->source = $source;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getBaseCurrency(): string
	{
		return $this->baseCurrency;
	}

	public function getTargetCurrency(): string
	{
		return $this->targetCurrency;
	}

	public function getRate(): string
	{
		return $this->rate;
	}

	public function setRate(string $rate, string $source = 'manual'): self
	{
		$this->rate = $rate;
		$this->source = $source;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getSource(): string
	{
		return $this->source;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
