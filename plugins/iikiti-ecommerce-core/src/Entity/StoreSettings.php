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

	public const PRICE_LIST_STRATEGY_LOWEST = 'lowest';
	public const PRICE_LIST_STRATEGY_HIGHEST_PRIORITY = 'highest_priority';

	public const CLOSED_BEHAVIOR_BLOCK_CHECKOUT = 'block_checkout';
	public const CLOSED_BEHAVIOR_ALLOW_SCHEDULED = 'allow_scheduled';
	public const CLOSED_BEHAVIOR_NOTICE_ONLY = 'notice_only';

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

	#[ORM\Column(name: 'order_modification_window_minutes', type: Types::INTEGER)]
	private int $orderModificationWindowMinutes = 30;

	#[ORM\Column(name: 'allow_order_address_change', type: Types::BOOLEAN)]
	private bool $allowOrderAddressChange = true;

	#[ORM\Column(name: 'allow_order_payment_change', type: Types::BOOLEAN)]
	private bool $allowOrderPaymentChange = true;

	#[ORM\Column(name: 'allow_order_self_cancel', type: Types::BOOLEAN)]
	private bool $allowOrderSelfCancel = true;

	#[ORM\Column(name: 'allow_digital_order_self_cancel', type: Types::BOOLEAN)]
	private bool $allowDigitalOrderSelfCancel = false;

	#[ORM\Column(name: 'price_list_resolution_strategy', type: Types::STRING, length: 32)]
	private string $priceListResolutionStrategy = self::PRICE_LIST_STRATEGY_LOWEST;

	#[ORM\Column(name: 'allow_coupon_stack_with_price_lists', type: Types::BOOLEAN, nullable: true)]
	private ?bool $allowCouponStackWithPriceLists = null;

	#[ORM\Column(name: 'hide_prices_from_guests', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $hidePricesFromGuests = false;

	#[ORM\Column(name: 'hide_add_to_cart_from_guests', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $hideAddToCartFromGuests = false;

	#[ORM\Column(name: 'guest_price_label', type: Types::STRING, length: 120, nullable: true)]
	private ?string $guestPriceLabel = null;

	#[ORM\Column(name: 'store_timezone', type: Types::STRING, length: 64)]
	private string $storeTimezone = 'UTC';

	#[ORM\Column(name: 'closed_behavior', type: Types::STRING, length: 32)]
	private string $closedBehavior = self::CLOSED_BEHAVIOR_NOTICE_ONLY;

	#[ORM\Column(name: 'closed_message', type: Types::TEXT, nullable: true)]
	private ?string $closedMessage = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'store_hours_json', type: Types::JSON, nullable: true)]
	private ?array $storeHoursJson = null;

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

	public function getOrderModificationWindowMinutes(): int
	{
		return $this->orderModificationWindowMinutes;
	}

	public function setOrderModificationWindowMinutes(int $minutes): self
	{
		$this->orderModificationWindowMinutes = max(0, min(1440, $minutes));
		$this->touch();

		return $this;
	}

	public function isAllowOrderAddressChange(): bool
	{
		return $this->allowOrderAddressChange;
	}

	public function setAllowOrderAddressChange(bool $allow): self
	{
		$this->allowOrderAddressChange = $allow;
		$this->touch();

		return $this;
	}

	public function isAllowOrderPaymentChange(): bool
	{
		return $this->allowOrderPaymentChange;
	}

	public function setAllowOrderPaymentChange(bool $allow): self
	{
		$this->allowOrderPaymentChange = $allow;
		$this->touch();

		return $this;
	}

	public function isAllowOrderSelfCancel(): bool
	{
		return $this->allowOrderSelfCancel;
	}

	public function setAllowOrderSelfCancel(bool $allow): self
	{
		$this->allowOrderSelfCancel = $allow;
		$this->touch();

		return $this;
	}

	public function isAllowDigitalOrderSelfCancel(): bool
	{
		return $this->allowDigitalOrderSelfCancel;
	}

	public function setAllowDigitalOrderSelfCancel(bool $allow): self
	{
		$this->allowDigitalOrderSelfCancel = $allow;
		$this->touch();

		return $this;
	}

	public function getPriceListResolutionStrategy(): string
	{
		return $this->priceListResolutionStrategy;
	}

	public function setPriceListResolutionStrategy(string $strategy): self
	{
		if (!in_array($strategy, [self::PRICE_LIST_STRATEGY_LOWEST, self::PRICE_LIST_STRATEGY_HIGHEST_PRIORITY], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid price list resolution strategy "%s".', $strategy));
		}
		$this->priceListResolutionStrategy = $strategy;
		$this->touch();

		return $this;
	}

	public function getAllowCouponStackWithPriceLists(): ?bool
	{
		return $this->allowCouponStackWithPriceLists;
	}

	public function setAllowCouponStackWithPriceLists(?bool $allow): self
	{
		$this->allowCouponStackWithPriceLists = $allow;
		$this->touch();

		return $this;
	}

	public function isHidePricesFromGuests(): bool
	{
		return $this->hidePricesFromGuests;
	}

	public function setHidePricesFromGuests(bool $hide): self
	{
		$this->hidePricesFromGuests = $hide;
		$this->touch();

		return $this;
	}

	public function isHideAddToCartFromGuests(): bool
	{
		return $this->hideAddToCartFromGuests;
	}

	public function setHideAddToCartFromGuests(bool $hide): self
	{
		$this->hideAddToCartFromGuests = $hide;
		$this->touch();

		return $this;
	}

	public function getGuestPriceLabel(): ?string
	{
		return $this->guestPriceLabel;
	}

	public function setGuestPriceLabel(?string $label): self
	{
		$trimmed = null !== $label ? trim($label) : null;
		$this->guestPriceLabel = (null === $trimmed || '' === $trimmed) ? null : substr($trimmed, 0, 120);
		$this->touch();

		return $this;
	}

	public function getStoreTimezone(): string
	{
		return $this->storeTimezone;
	}

	public function setStoreTimezone(string $timezone): self
	{
		$this->storeTimezone = trim($timezone);
		$this->touch();

		return $this;
	}

	public function getClosedBehavior(): string
	{
		return $this->closedBehavior;
	}

	public function setClosedBehavior(string $behavior): self
	{
		if (!in_array($behavior, [self::CLOSED_BEHAVIOR_BLOCK_CHECKOUT, self::CLOSED_BEHAVIOR_ALLOW_SCHEDULED, self::CLOSED_BEHAVIOR_NOTICE_ONLY], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid closed behavior "%s".', $behavior));
		}
		$this->closedBehavior = $behavior;
		$this->touch();

		return $this;
	}

	public function getClosedMessage(): ?string
	{
		return $this->closedMessage;
	}

	public function setClosedMessage(?string $message): self
	{
		$trimmed = null !== $message ? trim($message) : null;
		$this->closedMessage = (null === $trimmed || '' === $trimmed) ? null : $trimmed;
		$this->touch();

		return $this;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getStoreHoursJson(): ?array
	{
		return $this->storeHoursJson;
	}

	/**
	 * @param array<string, mixed>|null $hours
	 */
	public function setStoreHoursJson(?array $hours): self
	{
		$this->storeHoursJson = $hours;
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
