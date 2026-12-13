<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\ConnectorSyncEventRepository;

/**
 * Operational sync ledger and inbound webhook deduplication log.
 * Stores ZERO raw PII payloads (only IDs, hashes, status codes, and sanitized error summaries).
 */
#[ORM\Entity(repositoryClass: ConnectorSyncEventRepository::class)]
#[ORM\Table(name: 'connector_sync_events')]
#[ORM\UniqueConstraint(name: 'uniq_conn_sync_idempotency', columns: ['site_id', 'connector_key', 'direction', 'idempotency_key'])]
#[ORM\Index(name: 'idx_conn_sync_site_created', columns: ['site_id', 'connector_key', 'created_at'])]
#[ORM\Index(name: 'idx_conn_sync_created_at', columns: ['created_at'])]
class ConnectorSyncEvent
{
	public const DIRECTION_OUTBOUND = 'outbound';
	public const DIRECTION_INBOUND = 'inbound';

	public const STATUS_QUEUED = 'queued';
	public const STATUS_SUCCEEDED = 'succeeded';
	public const STATUS_FAILED = 'failed';
	public const STATUS_SKIPPED = 'skipped';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'plugin_slug', type: Types::STRING, length: 80)]
	private string $pluginSlug;

	#[ORM\Column(name: 'connector_key', type: Types::STRING, length: 64)]
	private string $connectorKey;

	#[ORM\Column(name: 'direction', type: Types::STRING, length: 16)]
	private string $direction;

	#[ORM\Column(name: 'event_key', type: Types::STRING, length: 80)]
	private string $eventKey;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 191)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_QUEUED;

	#[ORM\Column(name: 'attempt_count', type: Types::INTEGER)]
	private int $attemptCount = 0;

	#[ORM\Column(name: 'http_status', type: Types::INTEGER, nullable: true)]
	private ?int $httpStatus = null;

	#[ORM\Column(name: 'error_summary', type: Types::STRING, length: 255, nullable: true)]
	private ?string $errorSummary = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'processed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $processedAt = null;

	public function __construct(
		int $siteId,
		string $pluginSlug,
		string $connectorKey,
		string $direction,
		string $eventKey,
		string $idempotencyKey,
	) {
		$this->siteId = $siteId;
		$this->pluginSlug = mb_substr(trim($pluginSlug), 0, 80);
		$this->connectorKey = mb_substr(trim($connectorKey), 0, 64);
		$this->direction = mb_substr(trim($direction), 0, 16);
		$this->eventKey = mb_substr(trim($eventKey), 0, 80);
		$this->idempotencyKey = mb_substr(trim($idempotencyKey), 0, 191);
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

	public function getPluginSlug(): string
	{
		return $this->pluginSlug;
	}

	public function getConnectorKey(): string
	{
		return $this->connectorKey;
	}

	public function getDirection(): string
	{
		return $this->direction;
	}

	public function getEventKey(): string
	{
		return $this->eventKey;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function markResult(string $status, ?int $httpStatus = null, ?string $errorSummary = null): self
	{
		++$this->attemptCount;
		$this->status = mb_substr(trim($status), 0, 24);
		$this->httpStatus = $httpStatus;
		$this->errorSummary = null !== $errorSummary ? mb_substr(trim($errorSummary), 0, 255) : null;
		$this->processedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'pluginSlug' => $this->pluginSlug,
			'connectorKey' => $this->connectorKey,
			'direction' => $this->direction,
			'eventKey' => $this->eventKey,
			'idempotencyKey' => $this->idempotencyKey,
			'status' => $this->status,
			'attemptCount' => $this->attemptCount,
			'httpStatus' => $this->httpStatus,
			'errorSummary' => $this->errorSummary,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'processedAt' => $this->processedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
