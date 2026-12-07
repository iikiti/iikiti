<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_cycles')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_sub_cycle_period', columns: ['site_id', 'subscription_id', 'period_start', 'period_end'])]
#[ORM\UniqueConstraint(name: 'uniq_ecom_sub_cycle_idempotency', columns: ['site_id', 'idempotency_key'])]
class SubscriptionInvoiceCycle
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Column(name: 'period_start', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $periodStart;

	#[ORM\Column(name: 'period_end', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $periodEnd;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT, nullable: true)]
	private ?int $orderId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 32)]
	private string $status = 'pending';

	public function __construct(
		int $siteId,
		int $subscriptionId,
		\DateTimeImmutable $periodStart,
		\DateTimeImmutable $periodEnd,
		string $idempotencyKey,
	) {
		$this->siteId = $siteId;
		$this->subscriptionId = $subscriptionId;
		$this->periodStart = $periodStart;
		$this->periodEnd = $periodEnd;
		$this->idempotencyKey = substr(trim($idempotencyKey), 0, 128);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function setOrderId(?int $orderId): self
	{
		$this->orderId = $orderId;

		return $this;
	}
}
