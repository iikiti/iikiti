<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Events\Repository\BookableResourceRepository;

#[ORM\Entity(repositoryClass: BookableResourceRepository::class)]
#[DbObjectDiscriminator('bookableresource')]
class BookableResource extends DbObject
{
	public const SITE_SPECIFIC = true;

	public const string KIND_APPOINTMENT = 'appointment';
	public const string KIND_ROOM = 'room';
	public const string KIND_EQUIPMENT = 'equipment';
	public const string KIND_STAFF = 'staff';

	/** @var list<string> */
	public const array KINDS = [
		self::KIND_APPOINTMENT,
		self::KIND_ROOM,
		self::KIND_EQUIPMENT,
		self::KIND_STAFF,
	];

	#[ORM\Column(name: 'evt_res_slug', type: Types::STRING, length: 191, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'evt_res_kind', type: Types::STRING, length: 32, nullable: true)]
	private ?string $kind = self::KIND_APPOINTMENT;

	#[ORM\Column(name: 'evt_res_timezone', type: Types::STRING, length: 64, nullable: true)]
	private ?string $timezone = 'UTC';

	#[ORM\Column(name: 'evt_res_slot_duration_min', type: Types::INTEGER, nullable: true)]
	private ?int $slotDurationMin = 60;

	#[ORM\Column(name: 'evt_res_buffer_before_min', type: Types::INTEGER, nullable: true)]
	private ?int $bufferBeforeMin = 0;

	#[ORM\Column(name: 'evt_res_buffer_after_min', type: Types::INTEGER, nullable: true)]
	private ?int $bufferAfterMin = 0;

	#[ORM\Column(name: 'evt_res_capacity', type: Types::INTEGER, nullable: true)]
	private ?int $capacity = 1;

	#[ORM\Column(name: 'evt_res_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $priceMinor = 0;

	#[ORM\Column(name: 'evt_res_deposit_minor', type: Types::BIGINT, nullable: true)]
	private ?int $depositMinor = null;

	#[ORM\Column(name: 'evt_res_currency', type: Types::STRING, length: 3, nullable: true)]
	private ?string $currencyCode = 'USD';

	#[ORM\Column(name: 'evt_res_ecommerce_variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $ecommerceVariantId = null;

	#[ORM\Column(name: 'evt_res_enabled', type: Types::BOOLEAN, nullable: true)]
	private ?bool $enabled = true;

	public function __construct()
	{
		$this->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->setCreatorId(0);
	}

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): self
	{
		$this->slug = strtolower(trim($slug));

		return $this;
	}

	public function getKind(): string
	{
		return $this->kind ?? self::KIND_APPOINTMENT;
	}

	public function setKind(string $kind): self
	{
		if (!in_array($kind, self::KINDS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid resource kind "%s".', $kind));
		}
		$this->kind = $kind;

		return $this;
	}

	public function getTimezone(): string
	{
		return $this->timezone ?? 'UTC';
	}

	public function setTimezone(string $timezone): self
	{
		$tz = trim($timezone);
		new \DateTimeZone($tz);
		$this->timezone = $tz;

		return $this;
	}

	public function getSlotDurationMin(): int
	{
		return max(5, $this->slotDurationMin ?? 60);
	}

	public function setSlotDurationMin(int $minutes): self
	{
		if ($minutes < 5 || $minutes > 1440) {
			throw new \InvalidArgumentException('Slot duration must be between 5 and 1440 minutes.');
		}
		$this->slotDurationMin = $minutes;

		return $this;
	}

	public function getBufferBeforeMin(): int
	{
		return max(0, $this->bufferBeforeMin ?? 0);
	}

	public function setBufferBeforeMin(int $minutes): self
	{
		if ($minutes < 0 || $minutes > 480) {
			throw new \InvalidArgumentException('Buffer before must be between 0 and 480 minutes.');
		}
		$this->bufferBeforeMin = $minutes;

		return $this;
	}

	public function getBufferAfterMin(): int
	{
		return max(0, $this->bufferAfterMin ?? 0);
	}

	public function setBufferAfterMin(int $minutes): self
	{
		if ($minutes < 0 || $minutes > 480) {
			throw new \InvalidArgumentException('Buffer after must be between 0 and 480 minutes.');
		}
		$this->bufferAfterMin = $minutes;

		return $this;
	}

	public function getCapacity(): int
	{
		return max(1, $this->capacity ?? 1);
	}

	public function setCapacity(int $capacity): self
	{
		if ($capacity < 1) {
			throw new \InvalidArgumentException('Resource capacity must be at least 1.');
		}
		$this->capacity = $capacity;

		return $this;
	}

	public function getPriceMinor(): int
	{
		return max(0, $this->priceMinor ?? 0);
	}

	public function setPriceMinor(int $priceMinor): self
	{
		if ($priceMinor < 0) {
			throw new \InvalidArgumentException('Price must be non-negative.');
		}
		$this->priceMinor = $priceMinor;

		return $this;
	}

	public function getDepositMinor(): ?int
	{
		return $this->depositMinor;
	}

	public function setDepositMinor(?int $depositMinor): self
	{
		if (null !== $depositMinor && $depositMinor < 0) {
			throw new \InvalidArgumentException('Deposit must be non-negative.');
		}
		$this->depositMinor = $depositMinor;

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode ?? 'USD';
	}

	public function setCurrencyCode(string $currencyCode): self
	{
		$code = strtoupper(trim($currencyCode));
		if (3 !== strlen($code)) {
			throw new \InvalidArgumentException('Currency code must be a 3-letter ISO code.');
		}
		$this->currencyCode = $code;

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

	public function isEnabled(): bool
	{
		return true === $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function getName(): string
	{
		$raw = $this->getProperties()->get('title')?->getValue();

		return is_string($raw) ? $raw : ($this->slug ?? '');
	}

	public function setName(string $name): self
	{
		$this->setProperty('title', trim($name));

		return $this;
	}

	public function getDescription(): string
	{
		$raw = $this->getProperties()->get('description')?->getValue();

		return is_string($raw) ? $raw : '';
	}

	public function setDescription(string $description): self
	{
		$this->setProperty('description', trim($description));

		return $this;
	}
}
