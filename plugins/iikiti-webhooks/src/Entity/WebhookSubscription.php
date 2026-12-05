<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;

#[ORM\Entity(repositoryClass: WebhookSubscriptionRepository::class)]
#[ORM\Table(name: 'webhook_subscriptions')]
class WebhookSubscription
{
	public const DEFAULT_MAX_RETRIES = 5;
	public const DEFAULT_TIMEOUT_SECONDS = 10;

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(type: Types::STRING, length: 500, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(name: 'target_url', type: Types::STRING, length: 2048)]
	private string $targetUrl;

	/** @var list<string> */
	#[ORM\Column(name: 'event_types', type: Types::JSON, options: ['jsonb' => true])]
	private array $eventTypes = [];

	/** @var array<string,list<string>|string> */
	#[ORM\Column(name: 'event_filters', type: Types::JSON, options: ['jsonb' => true])]
	private array $eventFilters = [];

	/** @var array<string,string> */
	#[ORM\Column(name: 'custom_headers', type: Types::JSON, options: ['jsonb' => true])]
	private array $customHeaders = [];

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'max_retries', type: Types::SMALLINT)]
	private int $maxRetries = self::DEFAULT_MAX_RETRIES;

	#[ORM\Column(name: 'timeout_seconds', type: Types::SMALLINT)]
	private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS;

	#[ORM\Column(name: 'secret_prefix', type: Types::STRING, length: 24)]
	private string $secretPrefix = '';

	#[ORM\Column(name: 'secret_rotated_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $secretRotatedAt = null;

	#[ORM\Column(name: 'previous_secret_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $previousSecretExpiresAt = null;

	#[ORM\Column(name: 'consecutive_failures', type: Types::INTEGER)]
	private int $consecutiveFailures = 0;

	#[ORM\Column(name: 'circuit_open_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $circuitOpenUntil = null;

	#[ORM\Column(name: 'last_delivery_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastDeliveryAt = null;

	#[ORM\Column(name: 'last_status_code', type: Types::SMALLINT, nullable: true)]
	private ?int $lastStatusCode = null;

	#[ORM\Column(name: 'created_by', type: Types::BIGINT, nullable: true)]
	private ?int $createdBy = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<string>         $eventTypes
	 * @param array<string,string> $customHeaders
	 */
	public function __construct(
		int $siteId,
		string $name,
		string $targetUrl,
		array $eventTypes,
		array $customHeaders = [],
		?int $createdBy = null,
	) {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->name = $name;
		$this->targetUrl = $targetUrl;
		$this->eventTypes = $eventTypes;
		$this->customHeaders = $customHeaders;
		$this->createdBy = $createdBy;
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
		$this->name = $name;
		$this->touch();

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): self
	{
		$this->description = $description;
		$this->touch();

		return $this;
	}

	public function getTargetUrl(): string
	{
		return $this->targetUrl;
	}

	public function setTargetUrl(string $targetUrl): self
	{
		$this->targetUrl = $targetUrl;
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getEventTypes(): array
	{
		return $this->eventTypes;
	}

	/** @param list<string> $eventTypes */
	public function setEventTypes(array $eventTypes): self
	{
		$this->eventTypes = $eventTypes;
		$this->touch();

		return $this;
	}

	/** @return array<string,list<string>|string> */
	public function getEventFilters(): array
	{
		return $this->eventFilters;
	}

	/** @param array<string,list<string>|string> $eventFilters */
	public function setEventFilters(array $eventFilters): self
	{
		$this->eventFilters = $eventFilters;
		$this->touch();

		return $this;
	}

	/** @return array<string,string> */
	public function getCustomHeaders(): array
	{
		return $this->customHeaders;
	}

	/** @param array<string,string> $customHeaders */
	public function setCustomHeaders(array $customHeaders): self
	{
		$this->customHeaders = $customHeaders;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->touch();

		return $this;
	}

	public function getMaxRetries(): int
	{
		return $this->maxRetries;
	}

	public function setMaxRetries(int $maxRetries): self
	{
		$this->maxRetries = max(0, min(10, $maxRetries));
		$this->touch();

		return $this;
	}

	public function getTimeoutSeconds(): int
	{
		return $this->timeoutSeconds;
	}

	public function setTimeoutSeconds(int $timeoutSeconds): self
	{
		$this->timeoutSeconds = max(1, min(30, $timeoutSeconds));
		$this->touch();

		return $this;
	}

	public function getSecretPrefix(): string
	{
		return $this->secretPrefix;
	}

	public function setSecretPrefix(string $secretPrefix): self
	{
		$this->secretPrefix = $secretPrefix;
		$this->touch();

		return $this;
	}

	public function getSecretRotatedAt(): ?\DateTimeImmutable
	{
		return $this->secretRotatedAt;
	}

	public function setSecretRotatedAt(?\DateTimeImmutable $secretRotatedAt): self
	{
		$this->secretRotatedAt = $secretRotatedAt;
		$this->touch();

		return $this;
	}

	public function getPreviousSecretExpiresAt(): ?\DateTimeImmutable
	{
		return $this->previousSecretExpiresAt;
	}

	public function setPreviousSecretExpiresAt(?\DateTimeImmutable $previousSecretExpiresAt): self
	{
		$this->previousSecretExpiresAt = $previousSecretExpiresAt;
		$this->touch();

		return $this;
	}

	public function getConsecutiveFailures(): int
	{
		return $this->consecutiveFailures;
	}

	public function resetCircuitBreaker(): self
	{
		$this->consecutiveFailures = 0;
		$this->circuitOpenUntil = null;
		$this->touch();

		return $this;
	}

	public function getCircuitOpenUntil(): ?\DateTimeImmutable
	{
		return $this->circuitOpenUntil;
	}

	public function isCircuitOpen(?\DateTimeImmutable $now = null): bool
	{
		if (null === $this->circuitOpenUntil) {
			return false;
		}
		$clock = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this->circuitOpenUntil > $clock;
	}

	public function getLastDeliveryAt(): ?\DateTimeImmutable
	{
		return $this->lastDeliveryAt;
	}

	public function getLastStatusCode(): ?int
	{
		return $this->lastStatusCode;
	}

	public function getCreatedBy(): ?int
	{
		return $this->createdBy;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'name' => $this->name,
			'description' => $this->description,
			'targetUrl' => $this->targetUrl,
			'eventTypes' => $this->getEventTypes(),
			'eventFilters' => $this->eventFilters,
			'customHeaders' => $this->customHeaders,
			'enabled' => $this->enabled,
			'maxRetries' => $this->maxRetries,
			'timeoutSeconds' => $this->timeoutSeconds,
			'secretPrefix' => $this->secretPrefix,
			'secretRotatedAt' => $this->secretRotatedAt?->format(\DateTimeInterface::ATOM),
			'previousSecretExpiresAt' => $this->previousSecretExpiresAt?->format(\DateTimeInterface::ATOM),
			'consecutiveFailures' => $this->consecutiveFailures,
			'circuitOpen' => $this->isCircuitOpen(),
			'circuitOpenUntil' => $this->circuitOpenUntil?->format(\DateTimeInterface::ATOM),
			'lastDeliveryAt' => $this->lastDeliveryAt?->format(\DateTimeInterface::ATOM),
			'lastStatusCode' => $this->lastStatusCode,
			'createdBy' => $this->getCreatedBy(),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
