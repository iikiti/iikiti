<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_payment_method_configs')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_payment_method_site_code', columns: ['site_id', 'gateway_code'])]
class PaymentMethodConfig
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'gateway_code', type: Types::STRING, length: 64)]
	private string $gatewayCode;

	#[ORM\Column(name: 'display_name', type: Types::STRING, length: 191)]
	private string $displayName;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = false;

	#[ORM\Column(name: 'capture_mode', type: Types::STRING, length: 32)]
	private string $captureMode = 'automatic';

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $gatewayCode, string $displayName)
	{
		$this->siteId = $siteId;
		$this->gatewayCode = substr(trim($gatewayCode), 0, 64);
		$this->displayName = substr(trim($displayName), 0, 191);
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

	public function getGatewayCode(): string
	{
		return $this->gatewayCode;
	}

	public function getDisplayName(): string
	{
		return $this->displayName;
	}

	public function setDisplayName(string $displayName): self
	{
		$this->displayName = substr(trim($displayName), 0, 191);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCaptureMode(): string
	{
		return $this->captureMode;
	}

	public function setCaptureMode(string $captureMode): self
	{
		if (!in_array($captureMode, ['automatic', 'manual'], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid capture_mode "%s".', $captureMode));
		}
		$this->captureMode = $captureMode;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
