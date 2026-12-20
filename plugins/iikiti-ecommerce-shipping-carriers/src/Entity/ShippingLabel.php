<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Url\UriHelper;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_shipping_labels')]
#[ORM\Index(name: 'idx_ecom_ship_label_shipment', columns: ['site_id', 'shipment_id'])]
#[ORM\Index(name: 'idx_ecom_ship_label_tracking', columns: ['site_id', 'tracking_number'])]
class ShippingLabel
{
	public const STATE_PURCHASED = 'purchased';
	public const STATE_VOIDED = 'voided';
	public const STATE_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'shipment_id', type: Types::BIGINT)]
	private int $shipmentId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'carrier_code', type: Types::STRING, length: 64)]
	private string $carrierCode;

	#[ORM\Column(name: 'service_code', type: Types::STRING, length: 96, nullable: true)]
	private ?string $serviceCode = null;

	#[ORM\Column(name: 'external_shipment_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalShipmentId = null;

	#[ORM\Column(name: 'external_rate_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalRateId = null;

	#[ORM\Column(name: 'tracking_number', type: Types::STRING, length: 191, nullable: true)]
	private ?string $trackingNumber = null;

	#[ORM\Column(name: 'tracking_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $trackingUrl = null;

	#[ORM\Column(name: 'label_format', type: Types::STRING, length: 8)]
	private string $labelFormat = 'pdf';

	#[ORM\Column(name: 'storage_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $storagePath = null;

	#[ORM\Column(name: 'sha256_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $sha256Hash = null;

	#[ORM\Column(name: 'file_size_bytes', type: Types::INTEGER)]
	private int $fileSizeBytes = 0;

	#[ORM\Column(name: 'cost_minor', type: Types::BIGINT)]
	private int $costMinor = 0;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_PURCHASED;

	#[ORM\Column(name: 'purchased_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $purchasedAt;

	#[ORM\Column(name: 'voided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $voidedAt = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	public function __construct(
		int $siteId,
		int $shipmentId,
		int $orderId,
		string $carrierCode,
		string $labelFormat,
		int $costMinor,
		string $currencyCode,
	) {
		$this->siteId = $siteId;
		$this->shipmentId = $shipmentId;
		$this->orderId = $orderId;
		$this->carrierCode = strtolower(substr(trim($carrierCode), 0, 64));
		$this->labelFormat = in_array(strtolower(trim($labelFormat)), ['pdf', 'zpl', 'png'], true) ? strtolower(trim($labelFormat)) : 'pdf';
		$this->costMinor = max(0, $costMinor);
		$this->currencyCode = strtoupper(substr(trim($currencyCode), 0, 3));
		$this->purchasedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getShipmentId(): int
	{
		return $this->shipmentId;
	}

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getCarrierCode(): string
	{
		return $this->carrierCode;
	}

	public function getServiceCode(): ?string
	{
		return $this->serviceCode;
	}

	public function setServiceCode(?string $serviceCode): self
	{
		$this->serviceCode = null !== $serviceCode ? substr(trim($serviceCode), 0, 96) : null;

		return $this;
	}

	public function getExternalShipmentId(): ?string
	{
		return $this->externalShipmentId;
	}

	public function setExternalShipmentId(?string $id): self
	{
		$this->externalShipmentId = null !== $id ? substr(trim($id), 0, 191) : null;

		return $this;
	}

	public function getExternalRateId(): ?string
	{
		return $this->externalRateId;
	}

	public function setExternalRateId(?string $id): self
	{
		$this->externalRateId = null !== $id ? substr(trim($id), 0, 191) : null;

		return $this;
	}

	public function getTrackingNumber(): ?string
	{
		return $this->trackingNumber;
	}

	public function setTrackingNumber(?string $trackingNumber): self
	{
		$this->trackingNumber = null !== $trackingNumber ? substr(trim($trackingNumber), 0, 191) : null;

		return $this;
	}

	public function getTrackingUrl(): ?string
	{
		return $this->trackingUrl;
	}

	public function setTrackingUrl(?string $url): self
	{
		if (null === $url || '' === trim($url)) {
			$this->trackingUrl = null;
		} else {
			$safe = UriHelper::sanitizeWebUrl(trim($url), ['https'], allowRootRelative: false);
			$this->trackingUrl = null !== $safe ? substr($safe, 0, 512) : null;
		}

		return $this;
	}

	public function getLabelFormat(): string
	{
		return $this->labelFormat;
	}

	public function getStoragePath(): ?string
	{
		return $this->storagePath;
	}

	public function setStoragePath(?string $path): self
	{
		$this->storagePath = $path;

		return $this;
	}

	public function getSha256Hash(): ?string
	{
		return $this->sha256Hash;
	}

	public function setSha256Hash(?string $hash): self
	{
		$this->sha256Hash = $hash;

		return $this;
	}

	public function getFileSizeBytes(): int
	{
		return $this->fileSizeBytes;
	}

	public function setFileSizeBytes(int $bytes): self
	{
		$this->fileSizeBytes = max(0, $bytes);

		return $this;
	}

	public function getCostMinor(): int
	{
		return $this->costMinor;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = substr(trim($state), 0, 32);

		return $this;
	}

	public function getPurchasedAt(): \DateTimeImmutable
	{
		return $this->purchasedAt;
	}

	public function getVoidedAt(): ?\DateTimeImmutable
	{
		return $this->voidedAt;
	}

	public function setVoidedAt(?\DateTimeImmutable $voidedAt): self
	{
		$this->voidedAt = $voidedAt;

		return $this;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): self
	{
		$this->expiresAt = $expiresAt;

		return $this;
	}
}
