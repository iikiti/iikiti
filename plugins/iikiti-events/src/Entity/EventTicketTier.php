<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_ticket_tiers')]
#[ORM\UniqueConstraint(name: 'uniq_evt_tier_event_code', columns: ['event_id', 'code'])]
#[ORM\Index(name: 'idx_evt_tier_site_event', columns: ['site_id', 'event_id'])]
class EventTicketTier
{
	public const string KIND_FREE = 'free';
	public const string KIND_PAID = 'paid';
	public const string KIND_DEPOSIT = 'deposit';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** References object_identity(id) ON DELETE CASCADE. */
	#[ORM\Column(name: 'event_id', type: Types::BIGINT)]
	private int $eventId;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 64)]
	private string $code;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'tier_kind', type: Types::STRING, length: 16)]
	private string $tierKind = self::KIND_FREE;

	#[ORM\Column(name: 'price_minor', type: Types::BIGINT)]
	private int $priceMinor = 0;

	#[ORM\Column(name: 'deposit_minor', type: Types::BIGINT, nullable: true)]
	private ?int $depositMinor = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'issue_tickets_on_deposit', type: Types::BOOLEAN)]
	private bool $issueTicketsOnDeposit = false;

	#[ORM\Column(name: 'capacity', type: Types::INTEGER, nullable: true)]
	private ?int $capacity = null;

	#[ORM\Column(name: 'min_per_order', type: Types::INTEGER)]
	private int $minPerOrder = 1;

	#[ORM\Column(name: 'max_per_order', type: Types::INTEGER)]
	private int $maxPerOrder = 10;

	#[ORM\Column(name: 'sale_start_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $saleStartAt = null;

	#[ORM\Column(name: 'sale_end_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $saleEndAt = null;

	#[ORM\Column(name: 'tax_class_code', type: Types::STRING, length: 64)]
	private string $taxClassCode = 'standard';

	#[ORM\Column(name: 'ecommerce_variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $ecommerceVariantId = null;

	#[ORM\Column(name: 'ecommerce_deposit_variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $ecommerceDepositVariantId = null;

	#[ORM\Column(name: 'ecommerce_balance_variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $ecommerceBalanceVariantId = null;

	#[ORM\Column(name: 'position', type: Types::INTEGER)]
	private int $position = 0;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	public function __construct(
		int $siteId,
		int $eventId,
		string $code,
		string $name,
		string $tierKind = self::KIND_FREE,
		int $priceMinor = 0,
		string $currencyCode = 'USD',
	) {
		$this->siteId = $siteId;
		$this->eventId = $eventId;
		$this->code = strtolower(trim($code));
		$this->name = trim($name);
		$this->setTierKind($tierKind);
		$this->priceMinor = max(0, $priceMinor);
		$this->currencyCode = strtoupper(trim($currencyCode));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getEventId(): int
	{
		return $this->eventId;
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
		$this->name = trim($name);

		return $this;
	}

	public function getTierKind(): string
	{
		return $this->tierKind;
	}

	public function setTierKind(string $tierKind): self
	{
		if (!in_array($tierKind, [self::KIND_FREE, self::KIND_PAID, self::KIND_DEPOSIT], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid ticket tier kind "%s".', $tierKind));
		}
		$this->tierKind = $tierKind;

		return $this;
	}

	public function getPriceMinor(): int
	{
		return $this->priceMinor;
	}

	public function setPriceMinor(int $priceMinor): self
	{
		$this->priceMinor = max(0, $priceMinor);

		return $this;
	}

	public function getDepositMinor(): ?int
	{
		return $this->depositMinor;
	}

	public function setDepositMinor(?int $depositMinor): self
	{
		$this->depositMinor = null !== $depositMinor ? max(0, $depositMinor) : null;

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function setCurrencyCode(string $currencyCode): self
	{
		$this->currencyCode = strtoupper(trim($currencyCode));

		return $this;
	}

	public function isIssueTicketsOnDeposit(): bool
	{
		return $this->issueTicketsOnDeposit;
	}

	public function setIssueTicketsOnDeposit(bool $issueTicketsOnDeposit): self
	{
		$this->issueTicketsOnDeposit = $issueTicketsOnDeposit;

		return $this;
	}

	public function getCapacity(): ?int
	{
		return $this->capacity;
	}

	public function setCapacity(?int $capacity): self
	{
		$this->capacity = null !== $capacity ? max(0, $capacity) : null;

		return $this;
	}

	public function getMinPerOrder(): int
	{
		return $this->minPerOrder;
	}

	public function setMinPerOrder(int $minPerOrder): self
	{
		$this->minPerOrder = max(1, $minPerOrder);

		return $this;
	}

	public function getMaxPerOrder(): int
	{
		return $this->maxPerOrder;
	}

	public function setMaxPerOrder(int $maxPerOrder): self
	{
		$this->maxPerOrder = max(1, $maxPerOrder);

		return $this;
	}

	public function getSaleStartAt(): ?\DateTimeImmutable
	{
		return $this->saleStartAt;
	}

	public function setSaleStartAt(?\DateTimeImmutable $saleStartAt): self
	{
		$this->saleStartAt = $saleStartAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getSaleEndAt(): ?\DateTimeImmutable
	{
		return $this->saleEndAt;
	}

	public function setSaleEndAt(?\DateTimeImmutable $saleEndAt): self
	{
		$this->saleEndAt = $saleEndAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getTaxClassCode(): string
	{
		return $this->taxClassCode;
	}

	public function setTaxClassCode(string $taxClassCode): self
	{
		$trimmed = trim($taxClassCode);
		$this->taxClassCode = '' !== $trimmed ? $trimmed : 'standard';

		return $this;
	}

	public function getEcommerceVariantId(): ?int
	{
		return $this->ecommerceVariantId;
	}

	public function setEcommerceVariantId(?int $variantId): self
	{
		$this->ecommerceVariantId = $variantId;

		return $this;
	}

	public function getEcommerceDepositVariantId(): ?int
	{
		return $this->ecommerceDepositVariantId;
	}

	public function setEcommerceDepositVariantId(?int $variantId): self
	{
		$this->ecommerceDepositVariantId = $variantId;

		return $this;
	}

	public function getEcommerceBalanceVariantId(): ?int
	{
		return $this->ecommerceBalanceVariantId;
	}

	public function setEcommerceBalanceVariantId(?int $variantId): self
	{
		$this->ecommerceBalanceVariantId = $variantId;

		return $this;
	}

	public function getPosition(): int
	{
		return $this->position;
	}

	public function setPosition(int $position): self
	{
		$this->position = $position;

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

	public function isOnSaleAt(\DateTimeImmutable $now): bool
	{
		if (!$this->enabled) {
			return false;
		}
		if (null !== $this->saleStartAt && $now < $this->saleStartAt) {
			return false;
		}
		if (null !== $this->saleEndAt && $now > $this->saleEndAt) {
			return false;
		}

		return true;
	}
}
