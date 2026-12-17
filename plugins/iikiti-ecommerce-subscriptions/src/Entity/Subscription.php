<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscriptions')]
#[ORM\Index(name: 'idx_ecom_sub_site_user', columns: ['site_id', 'user_id'])]
#[ORM\Index(name: 'idx_ecom_sub_renewal', columns: ['state', 'current_period_end'])]
class Subscription
{
	public const STATE_INCOMPLETE = 'incomplete';
	public const STATE_TRIALING = 'trialing';
	public const STATE_ACTIVE = 'active';
	public const STATE_PAST_DUE = 'past_due';
	public const STATE_PAUSED = 'paused';
	public const STATE_CANCELLED = 'cancelled';
	public const STATE_EXPIRED = 'expired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'plan_id', type: Types::BIGINT)]
	private int $planId;

	#[ORM\Column(name: 'gateway_code', type: Types::STRING, length: 64)]
	private string $gatewayCode;

	#[ORM\Column(name: 'external_subscription_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalSubscriptionId = null;

	#[ORM\Column(name: 'payment_method_token_ref', type: Types::STRING, length: 191, nullable: true)]
	private ?string $paymentMethodTokenRef = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_INCOMPLETE;

	#[ORM\Column(name: 'current_period_start', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $currentPeriodStart;

	#[ORM\Column(name: 'current_period_end', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $currentPeriodEnd;

	#[ORM\Column(name: 'cancel_at_period_end', type: Types::BOOLEAN)]
	private bool $cancelAtPeriodEnd = false;

	#[ORM\Column(name: 'dunning_attempt_count', type: Types::INTEGER)]
	private int $dunningAttemptCount = 0;

	public function __construct(
		int $siteId,
		int $userId,
		int $planId,
		string $gatewayCode,
		\DateTimeImmutable $periodStart,
		\DateTimeImmutable $periodEnd,
	) {
		$this->siteId = $siteId;
		$this->userId = $userId;
		$this->planId = $planId;
		$this->gatewayCode = trim($gatewayCode);
		$this->currentPeriodStart = $periodStart;
		$this->currentPeriodEnd = $periodEnd;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getPlanId(): int
	{
		return $this->planId;
	}

	public function setPlanId(int $planId): self
	{
		$this->planId = $planId;

		return $this;
	}

	public function setCurrentPeriod(\DateTimeImmutable $start, \DateTimeImmutable $end): self
	{
		$this->currentPeriodStart = $start;
		$this->currentPeriodEnd = $end;

		return $this;
	}

	public function getGatewayCode(): string
	{
		return $this->gatewayCode;
	}

	public function getExternalSubscriptionId(): ?string
	{
		return $this->externalSubscriptionId;
	}

	public function setExternalSubscriptionId(?string $id): self
	{
		$this->externalSubscriptionId = $id;

		return $this;
	}

	public function getPaymentMethodTokenRef(): ?string
	{
		return $this->paymentMethodTokenRef;
	}

	public function setPaymentMethodTokenRef(#[\SensitiveParameter] ?string $ref): self
	{
		$this->paymentMethodTokenRef = $ref;

		return $this;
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

	public function getCurrentPeriodStart(): \DateTimeImmutable
	{
		return $this->currentPeriodStart;
	}

	public function getCurrentPeriodEnd(): \DateTimeImmutable
	{
		return $this->currentPeriodEnd;
	}

	public function isCancelAtPeriodEnd(): bool
	{
		return $this->cancelAtPeriodEnd;
	}

	public function setCancelAtPeriodEnd(bool $cancel): self
	{
		$this->cancelAtPeriodEnd = $cancel;

		return $this;
	}

	public function getDunningAttemptCount(): int
	{
		return $this->dunningAttemptCount;
	}
}
