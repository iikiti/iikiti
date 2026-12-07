<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_usage_records')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_sub_usage_idempotency', columns: ['site_id', 'subscription_id', 'idempotency_key'])]
class SubscriptionUsageRecord
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'quantity', type: Types::BIGINT)]
	private int $quantity;

	#[ORM\Column(name: 'recorded_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $recordedAt;

	public function __construct(int $siteId, int $subscriptionId, string $idempotencyKey, int $quantity)
	{
		if ($quantity < 0) {
			throw new \InvalidArgumentException('Usage quantity must be >= 0.');
		}
		$this->siteId = $siteId;
		$this->subscriptionId = $subscriptionId;
		$this->idempotencyKey = substr(trim($idempotencyKey), 0, 128);
		$this->quantity = $quantity;
		$this->recordedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSubscriptionId(): int
	{
		return $this->subscriptionId;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}
}
