<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_shipping_tracking_events')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_ship_track_dedup', columns: ['site_id', 'carrier_code', 'external_event_id'])]
#[ORM\Index(name: 'idx_ecom_ship_track_shipment', columns: ['site_id', 'shipment_id', 'occurred_at'])]
class ShippingTrackingEvent
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'shipment_id', type: Types::BIGINT, nullable: true)]
	private ?int $shipmentId = null;

	#[ORM\Column(name: 'carrier_code', type: Types::STRING, length: 64)]
	private string $carrierCode;

	#[ORM\Column(name: 'tracking_number', type: Types::STRING, length: 191)]
	private string $trackingNumber;

	#[ORM\Column(name: 'external_event_id', type: Types::STRING, length: 191)]
	private string $externalEventId;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 32)]
	private string $status;

	#[ORM\Column(name: 'raw_status', type: Types::STRING, length: 128, nullable: true)]
	private ?string $rawStatus = null;

	#[ORM\Column(name: 'message', type: Types::STRING, length: 255, nullable: true)]
	private ?string $message = null;

	#[ORM\Column(name: 'location', type: Types::STRING, length: 191, nullable: true)]
	private ?string $location = null;

	#[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $occurredAt;

	#[ORM\Column(name: 'received_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $receivedAt;

	public function __construct(
		int $siteId,
		string $carrierCode,
		string $trackingNumber,
		string $externalEventId,
		string $status,
		\DateTimeImmutable $occurredAt,
	) {
		$this->siteId = $siteId;
		$this->carrierCode = strtolower(substr(trim($carrierCode), 0, 64));
		$this->trackingNumber = substr(trim($trackingNumber), 0, 191);
		$this->externalEventId = substr(trim($externalEventId), 0, 191);
		$this->status = strtolower(substr(trim($status), 0, 32));
		$this->occurredAt = $occurredAt;
		$this->receivedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getShipmentId(): ?int
	{
		return $this->shipmentId;
	}

	public function setShipmentId(?int $shipmentId): self
	{
		$this->shipmentId = $shipmentId;

		return $this;
	}

	public function getCarrierCode(): string
	{
		return $this->carrierCode;
	}

	public function getTrackingNumber(): string
	{
		return $this->trackingNumber;
	}

	public function getExternalEventId(): string
	{
		return $this->externalEventId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getRawStatus(): ?string
	{
		return $this->rawStatus;
	}

	public function setRawStatus(?string $rawStatus): self
	{
		$this->rawStatus = null !== $rawStatus ? mb_substr(trim($rawStatus), 0, 128) : null;

		return $this;
	}

	public function getMessage(): ?string
	{
		return $this->message;
	}

	public function setMessage(?string $message): self
	{
		$this->message = null !== $message ? mb_substr(trim($message), 0, 255) : null;

		return $this;
	}

	public function getLocation(): ?string
	{
		return $this->location;
	}

	public function setLocation(?string $location): self
	{
		$this->location = null !== $location ? mb_substr(trim($location), 0, 191) : null;

		return $this;
	}

	public function getOccurredAt(): \DateTimeImmutable
	{
		return $this->occurredAt;
	}

	public function getReceivedAt(): \DateTimeImmutable
	{
		return $this->receivedAt;
	}
}
