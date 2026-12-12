<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_broken_links')]
#[ORM\UniqueConstraint(name: 'uq_ch_broken_links_site_source_url', columns: ['site_id', 'source_type', 'source_id', 'url_hash'])]
#[ORM\Index(name: 'idx_ch_broken_links_site_status', columns: ['site_id', 'status', 'last_checked_at'])]
#[ORM\Index(name: 'idx_ch_broken_links_source', columns: ['source_id'])]
class ContentHealthBrokenLink
{
	public const STATUS_OPEN = 'open';
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_RESOLVED = 'resolved';
	public const SCOPE_INTERNAL = 'internal';
	public const SCOPE_EXTERNAL = 'external';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'source_type', type: Types::STRING, length: 32)]
	private string $sourceType;

	#[ORM\Column(name: 'source_id', type: Types::BIGINT)]
	private int|string $sourceId;

	#[ORM\Column(name: 'source_title', type: Types::STRING, length: 255)]
	private string $sourceTitle = '';

	#[ORM\Column(name: 'source_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $sourcePath = null;

	#[ORM\Column(name: 'block_id', type: Types::STRING, length: 128, nullable: true)]
	private ?string $blockId = null;

	#[ORM\Column(name: 'target_url', type: Types::STRING, length: 2048)]
	private string $targetUrl;

	#[ORM\Column(name: 'url_hash', type: Types::STRING, length: 64)]
	private string $urlHash;

	#[ORM\Column(name: 'link_scope', type: Types::STRING, length: 16)]
	private string $linkScope;

	#[ORM\Column(name: 'http_status', type: Types::SMALLINT, nullable: true)]
	private ?int $httpStatus = null;

	#[ORM\Column(name: 'failure_reason', type: Types::STRING, length: 64)]
	private string $failureReason;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = self::STATUS_OPEN;

	#[ORM\Column(name: 'consecutive_failures', type: Types::INTEGER)]
	private int $consecutiveFailures = 1;

	#[ORM\Column(name: 'first_detected_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $firstDetectedAt;

	#[ORM\Column(name: 'last_checked_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $lastCheckedAt;

	#[ORM\Column(name: 'resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $resolvedAt = null;

	#[ORM\Column(name: 'last_scan_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $lastScanId = null;

	public function __construct(
		int $siteId,
		string $sourceType,
		int $sourceId,
		string $targetUrl,
		string $linkScope,
		string $failureReason,
	) {
		$this->siteId = $siteId;
		$this->sourceType = $sourceType;
		$this->sourceId = $sourceId;
		$this->targetUrl = substr($targetUrl, 0, 2048);
		$this->urlHash = hash('sha256', $this->targetUrl);
		$this->linkScope = $linkScope;
		$this->failureReason = substr($failureReason, 0, 64);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->firstDetectedAt = $now;
		$this->lastCheckedAt = $now;
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getSourceType(): string
	{
		return $this->sourceType;
	}

	public function getSourceId(): int
	{
		return (int) $this->sourceId;
	}

	public function getSourceTitle(): string
	{
		return $this->sourceTitle;
	}

	public function setSourceTitle(string $v): self
	{
		$this->sourceTitle = substr($v, 0, 255);

		return $this;
	}

	public function getSourcePath(): ?string
	{
		return $this->sourcePath;
	}

	public function setSourcePath(?string $v): self
	{
		$this->sourcePath = null !== $v ? substr($v, 0, 512) : null;

		return $this;
	}

	public function getBlockId(): ?string
	{
		return $this->blockId;
	}

	public function setBlockId(?string $v): self
	{
		$this->blockId = null !== $v ? substr($v, 0, 128) : null;

		return $this;
	}

	public function getTargetUrl(): string
	{
		return $this->targetUrl;
	}

	public function getUrlHash(): string
	{
		return $this->urlHash;
	}

	public function getLinkScope(): string
	{
		return $this->linkScope;
	}

	public function getHttpStatus(): ?int
	{
		return $this->httpStatus;
	}

	public function setHttpStatus(?int $v): self
	{
		$this->httpStatus = $v;

		return $this;
	}

	public function getFailureReason(): string
	{
		return $this->failureReason;
	}

	public function setFailureReason(string $v): self
	{
		$this->failureReason = substr($v, 0, 64);

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $v): self
	{
		$this->status = $v;

		return $this;
	}

	public function getConsecutiveFailures(): int
	{
		return $this->consecutiveFailures;
	}

	public function setConsecutiveFailures(int $v): self
	{
		$this->consecutiveFailures = $v;

		return $this;
	}

	public function getFirstDetectedAt(): \DateTimeImmutable
	{
		return $this->firstDetectedAt;
	}

	public function getLastCheckedAt(): \DateTimeImmutable
	{
		return $this->lastCheckedAt;
	}

	public function setLastCheckedAt(\DateTimeImmutable $v): self
	{
		$this->lastCheckedAt = $v;

		return $this;
	}

	public function getResolvedAt(): ?\DateTimeImmutable
	{
		return $this->resolvedAt;
	}

	public function setResolvedAt(?\DateTimeImmutable $v): self
	{
		$this->resolvedAt = $v;

		return $this;
	}

	public function getLastScanId(): ?int
	{
		return null === $this->lastScanId ? null : (int) $this->lastScanId;
	}

	public function setLastScanId(?int $v): self
	{
		$this->lastScanId = $v;

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'sourceType' => $this->sourceType,
			'sourceId' => $this->getSourceId(),
			'sourceTitle' => $this->sourceTitle,
			'sourcePath' => $this->sourcePath,
			'blockId' => $this->blockId,
			'targetUrl' => $this->targetUrl,
			'linkScope' => $this->linkScope,
			'httpStatus' => $this->httpStatus,
			'failureReason' => $this->failureReason,
			'status' => $this->status,
			'consecutiveFailures' => $this->consecutiveFailures,
			'firstDetectedAt' => $this->firstDetectedAt->format(\DateTimeInterface::ATOM),
			'lastCheckedAt' => $this->lastCheckedAt->format(\DateTimeInterface::ATOM),
			'resolvedAt' => $this->resolvedAt?->format(\DateTimeInterface::ATOM),
			'lastScanId' => $this->getLastScanId(),
		];
	}
}
