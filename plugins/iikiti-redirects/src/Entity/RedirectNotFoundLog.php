<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Redirects\Repository\RedirectNotFoundLogRepository;

#[ORM\Entity(repositoryClass: RedirectNotFoundLogRepository::class)]
#[ORM\Table(name: 'redirect_not_found_logs')]
#[ORM\UniqueConstraint(name: 'uq_redirect_404_site_path_hash', columns: ['site_id', 'path_hash'])]
#[ORM\Index(name: 'idx_redirect_404_site_status_hits', columns: ['site_id', 'status', 'hit_count', 'last_seen_at'])]
#[ORM\Index(name: 'idx_redirect_404_site_status_seen', columns: ['site_id', 'status', 'last_seen_at'])]
class RedirectNotFoundLog
{
	public const STATUS_OPEN = 'open';
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_RESOLVED = 'resolved';

	/** @var list<string> */
	public const VALID_STATUSES = [
		self::STATUS_OPEN,
		self::STATUS_IGNORED,
		self::STATUS_RESOLVED,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'path', type: Types::STRING, length: 512)]
	private string $path;

	#[ORM\Column(name: 'path_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $pathHash;

	#[ORM\Column(name: 'hit_count', type: Types::BIGINT)]
	private int $hitCount = 1;

	#[ORM\Column(name: 'first_seen_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $firstSeenAt;

	#[ORM\Column(name: 'last_seen_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $lastSeenAt;

	#[ORM\Column(name: 'last_referrer', type: Types::STRING, length: 512, nullable: true)]
	private ?string $lastReferrer = null;

	#[ORM\Column(name: 'last_user_agent', type: Types::STRING, length: 255, nullable: true)]
	private ?string $lastUserAgent = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_OPEN;

	#[ORM\Column(name: 'resolved_redirect_id', type: Types::BIGINT, nullable: true)]
	private ?int $resolvedRedirectId = null;

	#[ORM\Column(name: 'resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $resolvedAt = null;

	public function __construct(int $siteId, string $path)
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->path = $path;
		$this->pathHash = hash('sha256', $path);
		$this->firstSeenAt = $now;
		$this->lastSeenAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function getPathHash(): string
	{
		return $this->pathHash;
	}

	public function getHitCount(): int
	{
		return $this->hitCount;
	}

	public function getFirstSeenAt(): \DateTimeImmutable
	{
		return $this->firstSeenAt;
	}

	public function getLastSeenAt(): \DateTimeImmutable
	{
		return $this->lastSeenAt;
	}

	public function getLastReferrer(): ?string
	{
		return $this->lastReferrer;
	}

	public function getLastUserAgent(): ?string
	{
		return $this->lastUserAgent;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): void
	{
		$this->status = $status;
	}

	public function getResolvedRedirectId(): ?int
	{
		return $this->resolvedRedirectId;
	}

	public function setResolvedRedirectId(?int $resolvedRedirectId): void
	{
		$this->resolvedRedirectId = $resolvedRedirectId;
	}

	public function getResolvedAt(): ?\DateTimeImmutable
	{
		return $this->resolvedAt;
	}

	public function setResolvedAt(?\DateTimeImmutable $resolvedAt): void
	{
		$this->resolvedAt = $resolvedAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'path' => $this->path,
			'hitCount' => $this->hitCount,
			'firstSeenAt' => $this->firstSeenAt->format(\DateTimeInterface::ATOM),
			'lastSeenAt' => $this->lastSeenAt->format(\DateTimeInterface::ATOM),
			'lastReferrer' => $this->lastReferrer,
			'lastUserAgent' => $this->lastUserAgent,
			'status' => $this->status,
			'resolvedRedirectId' => $this->resolvedRedirectId,
			'resolvedAt' => $this->resolvedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
