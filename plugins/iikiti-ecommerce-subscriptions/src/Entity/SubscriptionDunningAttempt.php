<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_dunning_attempts')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_dunning_attempt_idem', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_ecom_dunning_attempt_sub', columns: ['subscription_id', 'attempted_at'])]
#[ORM\Index(name: 'idx_ecom_dunning_attempt_site_status', columns: ['site_id', 'status', 'attempted_at'])]
class SubscriptionDunningAttempt
{
	public const string STATUS_PENDING = 'pending';
	public const string STATUS_SUCCEEDED = 'succeeded';
	public const string STATUS_FAILED = 'failed';
	public const string STATUS_SKIPPED = 'skipped';

	public const string SOURCE_RENEWAL = 'renewal';
	public const string SOURCE_SCHEDULER = 'scheduler';
	public const string SOURCE_MANUAL = 'manual';
	public const string SOURCE_CARD_UPDATE = 'card_update';
	public const string SOURCE_WEBHOOK = 'webhook';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Column(name: 'cycle_id', type: Types::BIGINT, nullable: true)]
	private ?int $cycleId;

	#[ORM\Column(name: 'attempt_number', type: Types::INTEGER)]
	private int $attemptNumber;

	#[ORM\Column(name: 'source', type: Types::STRING, length: 24)]
	private string $source;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'gateway_code', type: Types::STRING, length: 64)]
	private string $gatewayCode;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'decline_type', type: Types::STRING, length: 16, nullable: true)]
	private ?string $declineType = null;

	#[ORM\Column(name: 'decline_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $declineCode = null;

	#[ORM\Column(name: 'failure_message', type: Types::STRING, length: 255, nullable: true)]
	private ?string $failureMessage = null;

	#[ORM\Column(name: 'gateway_reference', type: Types::STRING, length: 191, nullable: true)]
	private ?string $gatewayReference = null;

	#[ORM\Column(name: 'email_sender_key', type: Types::STRING, length: 64, nullable: true)]
	private ?string $emailSenderKey = null;

	#[ORM\Column(name: 'email_sent_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $emailSentAt = null;

	#[ORM\Column(name: 'attempted_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $attemptedAt;

	public function __construct(
		int $siteId,
		int $subscriptionId,
		?int $cycleId,
		int $attemptNumber,
		string $source,
		string $idempotencyKey,
		string $gatewayCode,
		?\DateTimeImmutable $attemptedAt = null,
	) {
		$this->siteId = $siteId;
		$this->subscriptionId = $subscriptionId;
		$this->cycleId = $cycleId;
		$this->attemptNumber = max(0, $attemptNumber);
		$this->source = substr(trim($source), 0, 24);
		$this->idempotencyKey = substr(trim($idempotencyKey), 0, 128);
		$this->gatewayCode = substr(trim($gatewayCode), 0, 64);
		$this->attemptedAt = $attemptedAt ?? new \DateTimeImmutable();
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

	public function getCycleId(): ?int
	{
		return $this->cycleId;
	}

	public function getAttemptNumber(): int
	{
		return $this->attemptNumber;
	}

	public function getSource(): string
	{
		return $this->source;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getGatewayCode(): string
	{
		return $this->gatewayCode;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getDeclineType(): ?string
	{
		return $this->declineType;
	}

	public function getDeclineCode(): ?string
	{
		return $this->declineCode;
	}

	public function getFailureMessage(): ?string
	{
		return $this->failureMessage;
	}

	public function getGatewayReference(): ?string
	{
		return $this->gatewayReference;
	}

	public function getEmailSenderKey(): ?string
	{
		return $this->emailSenderKey;
	}

	public function getEmailSentAt(): ?\DateTimeImmutable
	{
		return $this->emailSentAt;
	}

	public function getAttemptedAt(): \DateTimeImmutable
	{
		return $this->attemptedAt;
	}

	public function markSucceeded(?string $gatewayReference = null): self
	{
		$this->status = self::STATUS_SUCCEEDED;
		$this->gatewayReference = null !== $gatewayReference && '' !== trim($gatewayReference) ? substr(trim($gatewayReference), 0, 191) : null;
		$this->declineType = null;
		$this->declineCode = null;
		$this->failureMessage = null;

		return $this;
	}

	public function markFailed(
		?string $declineType,
		?string $declineCode,
		?string $failureMessage,
		?string $gatewayReference = null,
	): self {
		$this->status = self::STATUS_FAILED;
		$this->declineType = null !== $declineType ? substr(trim($declineType), 0, 16) : null;
		$this->declineCode = null !== $declineCode && '' !== trim($declineCode) ? substr(trim($declineCode), 0, 64) : null;
		$this->failureMessage = self::sanitizeMessage($failureMessage);
		$this->gatewayReference = null !== $gatewayReference && '' !== trim($gatewayReference) ? substr(trim($gatewayReference), 0, 191) : null;

		return $this;
	}

	public function markSkipped(?string $reason = null): self
	{
		$this->status = self::STATUS_SKIPPED;
		$this->failureMessage = self::sanitizeMessage($reason);

		return $this;
	}

	public function recordEmailSent(string $senderKey, \DateTimeImmutable $sentAt): self
	{
		$this->emailSenderKey = substr(trim($senderKey), 0, 64);
		$this->emailSentAt = $sentAt;

		return $this;
	}

	public function reclaimStalePending(\DateTimeImmutable $attemptedAt, string $source): self
	{
		$this->attemptedAt = $attemptedAt;
		$this->source = substr(trim($source), 0, 24);
		$this->status = self::STATUS_PENDING;

		return $this;
	}

	public static function sanitizeMessage(?string $message): ?string
	{
		if (null === $message) {
			return null;
		}
		$clean = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $message));

		return '' === $clean ? null : mb_substr($clean, 0, 255);
	}
}
