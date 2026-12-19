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

	public const DUNNING_NONE = 'none';
	public const DUNNING_IN_PROGRESS = 'in_progress';
	public const DUNNING_RECOVERED = 'recovered';
	public const DUNNING_EXHAUSTED = 'exhausted';
	public const DUNNING_CANCELLED = 'cancelled';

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

	#[ORM\Column(name: 'external_customer_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $externalCustomerId = null;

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

	#[ORM\Column(name: 'dunning_schedule_id', type: Types::BIGINT, nullable: true)]
	private ?int $dunningScheduleId = null;

	#[ORM\Column(name: 'dunning_status', type: Types::STRING, length: 32)]
	private string $dunningStatus = self::DUNNING_NONE;

	#[ORM\Column(name: 'dunning_started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $dunningStartedAt = null;

	#[ORM\Column(name: 'next_retry_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $nextRetryAt = null;

	#[ORM\Column(name: 'grace_period_ends_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $gracePeriodEndsAt = null;

	#[ORM\Column(name: 'last_payment_attempt_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastPaymentAttemptAt = null;

	#[ORM\Column(name: 'last_failure_type', type: Types::STRING, length: 16, nullable: true)]
	private ?string $lastFailureType = null;

	#[ORM\Column(name: 'last_failure_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $lastFailureCode = null;

	#[ORM\Column(name: 'last_failure_message', type: Types::STRING, length: 255, nullable: true)]
	private ?string $lastFailureMessage = null;

	#[ORM\Column(name: 'active_cycle_id', type: Types::BIGINT, nullable: true)]
	private ?int $activeCycleId = null;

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

	public function getExternalCustomerId(): ?string
	{
		return $this->externalCustomerId;
	}

	public function setExternalCustomerId(#[\SensitiveParameter] ?string $id): self
	{
		$this->externalCustomerId = null !== $id && '' !== trim($id) ? substr(trim($id), 0, 191) : null;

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

	public function incrementDunningAttemptCount(): self
	{
		++$this->dunningAttemptCount;

		return $this;
	}

	public function resetDunningAttemptCount(): self
	{
		$this->dunningAttemptCount = 0;

		return $this;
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

	public function getDunningStatus(): string
	{
		return $this->dunningStatus;
	}

	public function setDunningStatus(string $status): self
	{
		$this->dunningStatus = $status;

		return $this;
	}

	public function getDunningStartedAt(): ?\DateTimeImmutable
	{
		return $this->dunningStartedAt;
	}

	public function setDunningStartedAt(?\DateTimeImmutable $startedAt): self
	{
		$this->dunningStartedAt = $startedAt;

		return $this;
	}

	public function getNextRetryAt(): ?\DateTimeImmutable
	{
		return $this->nextRetryAt;
	}

	public function setNextRetryAt(?\DateTimeImmutable $nextRetryAt): self
	{
		$this->nextRetryAt = $nextRetryAt;

		return $this;
	}

	public function getGracePeriodEndsAt(): ?\DateTimeImmutable
	{
		return $this->gracePeriodEndsAt;
	}

	public function setGracePeriodEndsAt(?\DateTimeImmutable $graceEndsAt): self
	{
		$this->gracePeriodEndsAt = $graceEndsAt;

		return $this;
	}

	public function getLastPaymentAttemptAt(): ?\DateTimeImmutable
	{
		return $this->lastPaymentAttemptAt;
	}

	public function setLastPaymentAttemptAt(?\DateTimeImmutable $attemptedAt): self
	{
		$this->lastPaymentAttemptAt = $attemptedAt;

		return $this;
	}

	public function getLastFailureType(): ?string
	{
		return $this->lastFailureType;
	}

	public function getLastFailureCode(): ?string
	{
		return $this->lastFailureCode;
	}

	public function getLastFailureMessage(): ?string
	{
		return $this->lastFailureMessage;
	}

	public function recordFailureDetails(?string $type, ?string $code, ?string $message): self
	{
		$this->lastFailureType = null !== $type ? substr(trim($type), 0, 16) : null;
		$this->lastFailureCode = null !== $code && '' !== trim($code) ? substr(trim($code), 0, 64) : null;
		$this->lastFailureMessage = SubscriptionDunningAttempt::sanitizeMessage($message);

		return $this;
	}

	public function clearFailureDetails(): self
	{
		$this->lastFailureType = null;
		$this->lastFailureCode = null;
		$this->lastFailureMessage = null;

		return $this;
	}

	public function getActiveCycleId(): ?int
	{
		return $this->activeCycleId;
	}

	public function setActiveCycleId(?int $cycleId): self
	{
		$this->activeCycleId = $cycleId;

		return $this;
	}

	public function isInActiveGrace(\DateTimeImmutable $now): bool
	{
		return self::STATE_PAST_DUE === $this->state &&
			null !== $this->gracePeriodEndsAt &&
			$this->gracePeriodEndsAt >= $now;
	}

	public function isEntitled(\DateTimeImmutable $now): bool
	{
		if (in_array($this->state, [self::STATE_ACTIVE, self::STATE_TRIALING], true) && $this->currentPeriodEnd >= $now) {
			return true;
		}

		return $this->isInActiveGrace($now);
	}
}
