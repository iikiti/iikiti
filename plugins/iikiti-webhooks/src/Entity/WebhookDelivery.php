<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryRepository;

#[ORM\Entity(repositoryClass: WebhookDeliveryRepository::class)]
#[ORM\Table(name: 'webhook_deliveries')]
class WebhookDelivery
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_DELIVERING = 'delivering';
	public const STATUS_SUCCEEDED = 'succeeded';
	public const STATUS_RETRYING = 'retrying';
	public const STATUS_DEAD_LETTER = 'dead_letter';
	public const STATUS_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Column(name: 'delivery_uuid', type: Types::STRING, length: 48, unique: true)]
	private string $deliveryUuid;

	#[ORM\Column(name: 'event_type', type: Types::STRING, length: 128)]
	private string $eventType;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128, nullable: true)]
	private ?string $idempotencyKey = null;

	#[ORM\Column(name: 'payload_json', type: Types::TEXT)]
	private string $payloadJson;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'claimed_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $claimedUntil = null;

	#[ORM\Column(name: 'attempt_count', type: Types::SMALLINT)]
	private int $attemptCount = 0;

	#[ORM\Column(name: 'max_attempts', type: Types::SMALLINT)]
	private int $maxAttempts = 6;

	#[ORM\Column(name: 'next_attempt_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $nextAttemptAt = null;

	#[ORM\Column(name: 'last_http_status', type: Types::SMALLINT, nullable: true)]
	private ?int $lastHttpStatus = null;

	#[ORM\Column(name: 'last_error', type: Types::STRING, length: 500, nullable: true)]
	private ?string $lastError = null;

	#[ORM\Column(name: 'last_duration_ms', type: Types::INTEGER, nullable: true)]
	private ?int $lastDurationMs = null;

	#[ORM\Column(name: 'is_test', type: Types::BOOLEAN)]
	private bool $isTest = false;

	#[ORM\Column(name: 'replayed_from_delivery_id', type: Types::BIGINT, nullable: true)]
	private ?int $replayedFromDeliveryId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	public function __construct(
		int $siteId,
		int $subscriptionId,
		string $deliveryUuid,
		string $eventType,
		string $payloadJson,
		int $maxAttempts = 6,
		?string $idempotencyKey = null,
		bool $isTest = false,
		?int $replayedFromDeliveryId = null,
	) {
		$this->siteId = $siteId;
		$this->subscriptionId = $subscriptionId;
		$this->deliveryUuid = $deliveryUuid;
		$this->eventType = $eventType;
		$this->payloadJson = $payloadJson;
		$this->maxAttempts = max(1, min(11, $maxAttempts));
		$this->idempotencyKey = $idempotencyKey;
		$this->isTest = $isTest;
		$this->replayedFromDeliveryId = $replayedFromDeliveryId;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getDeliveryUuid(): string
	{
		return $this->deliveryUuid;
	}

	public function getEventType(): string
	{
		return $this->eventType;
	}

	public function getIdempotencyKey(): ?string
	{
		return $this->idempotencyKey;
	}

	public function getPayloadJson(): string
	{
		return $this->payloadJson;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getClaimedUntil(): ?\DateTimeImmutable
	{
		return $this->claimedUntil;
	}

	public function getAttemptCount(): int
	{
		return $this->attemptCount;
	}

	public function getMaxAttempts(): int
	{
		return $this->maxAttempts;
	}

	public function getNextAttemptAt(): ?\DateTimeImmutable
	{
		return $this->nextAttemptAt;
	}

	public function getLastHttpStatus(): ?int
	{
		return $this->lastHttpStatus;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function getLastDurationMs(): ?int
	{
		return $this->lastDurationMs;
	}

	public function isTest(): bool
	{
		return $this->isTest;
	}

	public function getReplayedFromDeliveryId(): ?int
	{
		return $this->replayedFromDeliveryId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	/** @return array<string,mixed> */
	public function toArray(bool $includePayload = false): array
	{
		$data = [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'subscriptionId' => $this->getSubscriptionId(),
			'deliveryUuid' => $this->deliveryUuid,
			'eventType' => $this->eventType,
			'idempotencyKey' => $this->idempotencyKey,
			'status' => $this->status,
			'attemptCount' => $this->attemptCount,
			'maxAttempts' => $this->maxAttempts,
			'nextAttemptAt' => $this->nextAttemptAt?->format(\DateTimeInterface::ATOM),
			'lastHttpStatus' => $this->lastHttpStatus,
			'lastError' => $this->lastError,
			'lastDurationMs' => $this->lastDurationMs,
			'isTest' => $this->isTest,
			'replayedFromDeliveryId' => $this->getReplayedFromDeliveryId(),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
		];
		if ($includePayload) {
			$data['payloadJson'] = $this->payloadJson;
		}

		return $data;
	}
}
