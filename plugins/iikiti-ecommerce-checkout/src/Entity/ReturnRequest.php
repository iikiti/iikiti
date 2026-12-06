<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_return_requests')]
#[ORM\Index(name: 'idx_ecom_rma_order', columns: ['site_id', 'order_id'])]
class ReturnRequest
{
	public const STATE_REQUESTED = 'requested';
	public const STATE_APPROVED = 'approved';
	public const STATE_RECEIVED = 'received';
	public const STATE_INSPECTED = 'inspected';
	public const STATE_REFUNDED = 'refunded';
	public const STATE_REJECTED = 'rejected';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_REQUESTED;

	#[ORM\Column(name: 'reason', type: Types::TEXT)]
	private string $reason;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, int $orderId, string $reason)
	{
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->reason = trim($reason);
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

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;

		return $this;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
