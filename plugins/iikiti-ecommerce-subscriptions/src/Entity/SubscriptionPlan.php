<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_plans')]
class SubscriptionPlan
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'interval_unit', type: Types::STRING, length: 16)]
	private string $intervalUnit = 'month';

	#[ORM\Column(name: 'interval_count', type: Types::INTEGER)]
	private int $intervalCount = 1;

	#[ORM\Column(name: 'trial_days', type: Types::INTEGER)]
	private int $trialDays = 0;

	#[ORM\Column(name: 'billing_mode', type: Types::STRING, length: 16)]
	private string $billingMode = 'licensed';

	#[ORM\Column(name: 'usage_aggregation', type: Types::STRING, length: 32)]
	private string $usageAggregation = 'sum';

	#[ORM\Column(name: 'grant_user_group_id', type: Types::BIGINT, nullable: true)]
	private ?int $grantUserGroupId = null;

	#[ORM\Column(name: 'price_minor', type: Types::BIGINT)]
	private int $priceMinor;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'dunning_schedule_id', type: Types::BIGINT, nullable: true)]
	private ?int $dunningScheduleId = null;

	public function __construct(int $siteId, int $variantId, int $priceMinor, string $currencyCode = 'USD')
	{
		$this->siteId = $siteId;
		$this->variantId = $variantId;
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

	public function getVariantId(): int
	{
		return $this->variantId;
	}

	public function getIntervalUnit(): string
	{
		return $this->intervalUnit;
	}

	public function getIntervalCount(): int
	{
		return $this->intervalCount;
	}

	public function getBillingMode(): string
	{
		return $this->billingMode;
	}

	public function getGrantUserGroupId(): ?int
	{
		return $this->grantUserGroupId;
	}

	public function getPriceMinor(): int
	{
		return $this->priceMinor;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function getTrialDays(): int
	{
		return $this->trialDays;
	}

	public function getUsageAggregation(): string
	{
		return $this->usageAggregation;
	}

	public function getDunningScheduleId(): ?int
	{
		return $this->dunningScheduleId;
	}

	public function setDunningScheduleId(?int $scheduleId): self
	{
		$this->dunningScheduleId = $scheduleId;

		return $this;
	}
}
