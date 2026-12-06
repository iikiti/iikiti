<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;

#[ORM\Entity(repositoryClass: StoreSettingsRepository::class)]
#[ORM\Table(name: 'ecommerce_store_settings')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_store_settings_site', columns: ['site_id'])]
class StoreSettings
{
	public const RESERVATION_CHECKOUT = 'checkout';
	public const RESERVATION_CART = 'cart';
	public const RESERVATION_PAYMENT_CAPTURE = 'payment_capture';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'base_currency', type: Types::STRING, length: 3)]
	private string $baseCurrency = 'USD';

	#[ORM\Column(name: 'tax_inclusive', type: Types::BOOLEAN)]
	private bool $taxInclusive = false;

	#[ORM\Column(name: 'reservation_policy', type: Types::STRING, length: 32)]
	private string $reservationPolicy = self::RESERVATION_CHECKOUT;

	#[ORM\Column(name: 'reservation_ttl_seconds', type: Types::INTEGER)]
	private int $reservationTtlSeconds = 900;

	#[ORM\Column(name: 'guest_cart_ttl_days', type: Types::INTEGER)]
	private int $guestCartTtlDays = 14;

	#[ORM\Column(name: 'order_number_prefix', type: Types::STRING, length: 16)]
	private string $orderNumberPrefix = 'ORD-';

	#[ORM\Column(name: 'invoice_number_prefix', type: Types::STRING, length: 16)]
	private string $invoiceNumberPrefix = 'INV-';

	#[ORM\Column(name: 'next_order_sequence', type: Types::BIGINT)]
	private int $nextOrderSequence = 1000;

	#[ORM\Column(name: 'next_invoice_sequence', type: Types::BIGINT)]
	private int $nextInvoiceSequence = 1000;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId)
	{
		$this->siteId = $siteId;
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

	public function setBaseCurrency(string $baseCurrency): self
	{
		$this->baseCurrency = strtoupper(trim($baseCurrency));
		$this->touch();

		return $this;
	}

	public function isTaxInclusive(): bool
	{
		return $this->taxInclusive;
	}

	public function setTaxInclusive(bool $taxInclusive): self
	{
		$this->taxInclusive = $taxInclusive;
		$this->touch();

		return $this;
	}

	public function getReservationPolicy(): string
	{
		return $this->reservationPolicy;
	}

	public function setReservationPolicy(string $policy): self
	{
		if (!in_array($policy, [self::RESERVATION_CHECKOUT, self::RESERVATION_CART, self::RESERVATION_PAYMENT_CAPTURE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid reservation policy "%s".', $policy));
		}
		$this->reservationPolicy = $policy;
		$this->touch();

		return $this;
	}

	public function getReservationTtlSeconds(): int
	{
		return $this->reservationTtlSeconds;
	}

	public function setReservationTtlSeconds(int $seconds): self
	{
		$this->reservationTtlSeconds = max(60, min(86400, $seconds));
		$this->touch();

		return $this;
	}

	public function getGuestCartTtlDays(): int
	{
		return $this->guestCartTtlDays;
	}

	public function setGuestCartTtlDays(int $days): self
	{
		$this->guestCartTtlDays = max(1, min(90, $days));
		$this->touch();

		return $this;
	}

	public function getOrderNumberPrefix(): string
	{
		return $this->orderNumberPrefix;
	}

	public function setOrderNumberPrefix(string $prefix): self
	{
		$this->orderNumberPrefix = substr(trim($prefix), 0, 16);
		$this->touch();

		return $this;
	}

	public function getInvoiceNumberPrefix(): string
	{
		return $this->invoiceNumberPrefix;
	}

	public function setInvoiceNumberPrefix(string $prefix): self
	{
		$this->invoiceNumberPrefix = substr(trim($prefix), 0, 16);
		$this->touch();

		return $this;
	}

	public function getNextOrderSequence(): int
	{
		return $this->nextOrderSequence;
	}

	public function setNextOrderSequence(int $seq): self
	{
		$this->nextOrderSequence = max(1, $seq);
		$this->touch();

		return $this;
	}

	public function getNextInvoiceSequence(): int
	{
		return $this->nextInvoiceSequence;
	}

	public function setNextInvoiceSequence(int $seq): self
	{
		$this->nextInvoiceSequence = max(1, $seq);
		$this->touch();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
