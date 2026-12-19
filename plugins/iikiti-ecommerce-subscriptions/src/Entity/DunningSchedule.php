<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_dunning_schedules')]
#[ORM\Index(name: 'idx_ecom_dunning_sched_site', columns: ['site_id'])]
class DunningSchedule
{
	public const string EXHAUSTION_EXPIRE = 'expire';
	public const string EXHAUSTION_PAUSE = 'pause';

	public const string HARD_DECLINE_NORMAL = 'normal';
	public const string HARD_DECLINE_SKIP_KEEP_GRACE = 'skip_retries_keep_grace';
	public const string HARD_DECLINE_IMMEDIATE_EXHAUST = 'immediate_exhaust';

	public const array EXHAUSTION_ACTIONS = [self::EXHAUSTION_EXPIRE, self::EXHAUSTION_PAUSE];
	public const array HARD_DECLINE_POLICIES = [
		self::HARD_DECLINE_NORMAL,
		self::HARD_DECLINE_SKIP_KEEP_GRACE,
		self::HARD_DECLINE_IMMEDIATE_EXHAUST,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 128)]
	private string $name;

	#[ORM\Column(name: 'is_default', type: Types::BOOLEAN)]
	private bool $isDefault = false;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'grace_period_hours', type: Types::INTEGER)]
	private int $gracePeriodHours = 360;

	#[ORM\Column(name: 'exhaustion_action', type: Types::STRING, length: 16)]
	private string $exhaustionAction = self::EXHAUSTION_EXPIRE;

	#[ORM\Column(name: 'hard_decline_policy', type: Types::STRING, length: 32)]
	private string $hardDeclinePolicy = self::HARD_DECLINE_SKIP_KEEP_GRACE;

	#[ORM\Column(name: 'smart_retry_enabled', type: Types::BOOLEAN)]
	private bool $smartRetryEnabled = true;

	#[ORM\Column(name: 'quiet_hours_start', type: Types::SMALLINT, nullable: true)]
	private ?int $quietHoursStart = null;

	#[ORM\Column(name: 'quiet_hours_end', type: Types::SMALLINT, nullable: true)]
	private ?int $quietHoursEnd = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $name)
	{
		$this->siteId = $siteId;
		$this->name = self::sanitizeName($name);
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = self::sanitizeName($name);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isDefault(): bool
	{
		return $this->isDefault;
	}

	public function setIsDefault(bool $isDefault): self
	{
		$this->isDefault = $isDefault;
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

	public function getGracePeriodHours(): int
	{
		return $this->gracePeriodHours;
	}

	public function setGracePeriodHours(int $hours): self
	{
		$this->gracePeriodHours = max(1, min(2160, $hours));
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getExhaustionAction(): string
	{
		return $this->exhaustionAction;
	}

	public function setExhaustionAction(string $action): self
	{
		if (!in_array($action, self::EXHAUSTION_ACTIONS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported exhaustion action "%s".', $action));
		}
		$this->exhaustionAction = $action;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getHardDeclinePolicy(): string
	{
		return $this->hardDeclinePolicy;
	}

	public function setHardDeclinePolicy(string $policy): self
	{
		if (!in_array($policy, self::HARD_DECLINE_POLICIES, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported hard decline policy "%s".', $policy));
		}
		$this->hardDeclinePolicy = $policy;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isSmartRetryEnabled(): bool
	{
		return $this->smartRetryEnabled;
	}

	public function setSmartRetryEnabled(bool $enabled): self
	{
		$this->smartRetryEnabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getQuietHoursStart(): ?int
	{
		return $this->quietHoursStart;
	}

	public function getQuietHoursEnd(): ?int
	{
		return $this->quietHoursEnd;
	}

	public function setQuietHours(?int $startUtcHour, ?int $endUtcHour): self
	{
		if (null === $startUtcHour || null === $endUtcHour) {
			$this->quietHoursStart = null;
			$this->quietHoursEnd = null;
		} else {
			$this->quietHoursStart = max(0, min(23, $startUtcHour));
			$this->quietHoursEnd = max(0, min(23, $endUtcHour));
		}
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private static function sanitizeName(string $name): string
	{
		$clean = trim($name);
		if ('' === $clean) {
			throw new \InvalidArgumentException('Dunning schedule name must not be empty.');
		}

		return mb_substr($clean, 0, 128);
	}
}
