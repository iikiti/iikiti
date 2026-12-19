<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_bopis_locations')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_bopis_loc_site_biz', columns: ['site_id', 'business_location_id'])]
#[ORM\Index(name: 'idx_ecom_bopis_loc_site_enabled', columns: ['site_id', 'pickup_enabled'])]
#[ORM\Index(name: 'idx_ecom_bopis_loc_site_warehouse', columns: ['site_id', 'warehouse_id'])]
class BopisLocationConfig
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'business_location_id', type: Types::BIGINT)]
	private int $businessLocationId;

	#[ORM\Column(name: 'warehouse_id', type: Types::BIGINT, nullable: true)]
	private ?int $warehouseId = null;

	#[ORM\Column(name: 'pickup_enabled', type: Types::BOOLEAN)]
	private bool $pickupEnabled = false;

	#[ORM\Column(name: 'pos_enabled', type: Types::BOOLEAN)]
	private bool $posEnabled = false;

	#[ORM\Column(name: 'prep_lead_time_minutes', type: Types::INTEGER)]
	private int $prepLeadTimeMinutes = 60;

	#[ORM\Column(name: 'pickup_slot_duration_minutes', type: Types::INTEGER)]
	private int $pickupSlotDurationMinutes = 30;

	#[ORM\Column(name: 'max_orders_per_slot', type: Types::INTEGER, nullable: true)]
	private ?int $maxOrdersPerSlot = null;

	#[ORM\Column(name: 'max_advance_days', type: Types::INTEGER)]
	private int $maxAdvanceDays = 14;

	#[ORM\Column(name: 'pickup_hold_days', type: Types::INTEGER)]
	private int $pickupHoldDays = 7;

	#[ORM\Column(name: 'pickup_fee_minor', type: Types::INTEGER)]
	private int $pickupFeeMinor = 0;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'pickup_hours_override_json', type: Types::JSON, nullable: true)]
	private ?array $pickupHoursOverrideJson = null;

	#[ORM\Column(name: 'pickup_instructions', type: Types::TEXT, nullable: true)]
	private ?string $pickupInstructions = null;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $businessLocationId)
	{
		$this->siteId = $siteId;
		$this->businessLocationId = $businessLocationId;
		$this->updatedAt = new \DateTimeImmutable();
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

	public function getWarehouseId(): ?int
	{
		return null !== $this->warehouseId ? (int) $this->warehouseId : null;
	}

	public function setWarehouseId(?int $warehouseId): self
	{
		$this->warehouseId = null !== $warehouseId && $warehouseId > 0 ? $warehouseId : null;
		$this->touch();

		return $this;
	}

	public function isPickupEnabled(): bool
	{
		return $this->pickupEnabled;
	}

	public function setPickupEnabled(bool $enabled): self
	{
		$this->pickupEnabled = $enabled;
		$this->touch();

		return $this;
	}

	public function isPosEnabled(): bool
	{
		return $this->posEnabled;
	}

	public function setPosEnabled(bool $enabled): self
	{
		$this->posEnabled = $enabled;
		$this->touch();

		return $this;
	}

	public function getPrepLeadTimeMinutes(): int
	{
		return $this->prepLeadTimeMinutes;
	}

	public function setPrepLeadTimeMinutes(int $minutes): self
	{
		$this->prepLeadTimeMinutes = max(0, min(10080, $minutes));
		$this->touch();

		return $this;
	}

	public function getPickupSlotDurationMinutes(): int
	{
		return $this->pickupSlotDurationMinutes;
	}

	public function setPickupSlotDurationMinutes(int $minutes): self
	{
		$this->pickupSlotDurationMinutes = max(15, min(240, $minutes));
		$this->touch();

		return $this;
	}

	public function getMaxOrdersPerSlot(): ?int
	{
		return $this->maxOrdersPerSlot;
	}

	public function setMaxOrdersPerSlot(?int $max): self
	{
		$this->maxOrdersPerSlot = null !== $max && $max > 0 ? $max : null;
		$this->touch();

		return $this;
	}

	public function getMaxAdvanceDays(): int
	{
		return $this->maxAdvanceDays;
	}

	public function setMaxAdvanceDays(int $days): self
	{
		$this->maxAdvanceDays = max(1, min(90, $days));
		$this->touch();

		return $this;
	}

	public function getPickupHoldDays(): int
	{
		return $this->pickupHoldDays;
	}

	public function setPickupHoldDays(int $days): self
	{
		$this->pickupHoldDays = max(1, min(30, $days));
		$this->touch();

		return $this;
	}

	public function getPickupFeeMinor(): int
	{
		return $this->pickupFeeMinor;
	}

	public function setPickupFeeMinor(int $feeMinor): self
	{
		$this->pickupFeeMinor = max(0, $feeMinor);
		$this->touch();

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getPickupHoursOverrideJson(): ?array
	{
		return $this->pickupHoursOverrideJson;
	}

	/** @param array<string, mixed>|null $json */
	public function setPickupHoursOverrideJson(?array $json): self
	{
		$this->pickupHoursOverrideJson = $json;
		$this->touch();

		return $this;
	}

	public function getPickupInstructions(): ?string
	{
		return $this->pickupInstructions;
	}

	public function setPickupInstructions(?string $instructions): self
	{
		$trimmed = null !== $instructions ? trim($instructions) : null;
		$this->pickupInstructions = (null === $trimmed || '' === $trimmed) ? null : $trimmed;
		$this->touch();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'businessLocationId' => $this->getBusinessLocationId(),
			'warehouseId' => $this->getWarehouseId(),
			'pickupEnabled' => $this->isPickupEnabled(),
			'posEnabled' => $this->isPosEnabled(),
			'prepLeadTimeMinutes' => $this->getPrepLeadTimeMinutes(),
			'pickupSlotDurationMinutes' => $this->getPickupSlotDurationMinutes(),
			'maxOrdersPerSlot' => $this->getMaxOrdersPerSlot(),
			'maxAdvanceDays' => $this->getMaxAdvanceDays(),
			'pickupHoldDays' => $this->getPickupHoldDays(),
			'pickupFeeMinor' => $this->getPickupFeeMinor(),
			'pickupHoursOverride' => $this->getPickupHoursOverrideJson(),
			'pickupInstructions' => $this->getPickupInstructions(),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
