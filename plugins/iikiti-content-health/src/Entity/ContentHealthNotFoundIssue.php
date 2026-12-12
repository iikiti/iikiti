<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_not_found_issues')]
#[ORM\UniqueConstraint(name: 'uq_ch_404_site_ref_path', columns: ['site_id', 'referrer_path_hash', 'path_hash'])]
#[ORM\Index(name: 'idx_ch_404_site_status_seen', columns: ['site_id', 'status', 'last_seen_at'])]
class ContentHealthNotFoundIssue
{
	public const STATUS_OPEN = 'open';
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_RESOLVED = 'resolved';
	public const PRIORITY_LOW = 'low';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 512)]
	private string $path;

	#[ORM\Column(name: 'path_hash', type: Types::STRING, length: 64)]
	private string $pathHash;

	#[ORM\Column(name: 'referrer_path', type: Types::STRING, length: 512)]
	private string $referrerPath;

	#[ORM\Column(name: 'referrer_path_hash', type: Types::STRING, length: 64)]
	private string $referrerPathHash;

	#[ORM\Column(name: 'referrer_object_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $referrerObjectId = null;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $priority = self::PRIORITY_LOW;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = self::STATUS_OPEN;

	#[ORM\Column(name: 'hit_count', type: Types::BIGINT)]
	private int|string $hitCount = 1;

	#[ORM\Column(name: 'first_seen_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $firstSeenAt;

	#[ORM\Column(name: 'last_seen_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $lastSeenAt;

	#[ORM\Column(name: 'resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $resolvedAt = null;

	public function __construct(int $siteId, string $path, string $referrerPath, ?int $referrerObjectId = null)
	{
		$this->siteId = $siteId;
		$this->path = substr($path, 0, 512);
		$this->pathHash = hash('sha256', $this->path);
		$this->referrerPath = substr($referrerPath, 0, 512);
		$this->referrerPathHash = hash('sha256', $this->referrerPath);
		$this->referrerObjectId = $referrerObjectId;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->firstSeenAt = $now;
		$this->lastSeenAt = $now;
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function getReferrerPath(): string
	{
		return $this->referrerPath;
	}

	public function getReferrerObjectId(): ?int
	{
		return null === $this->referrerObjectId ? null : (int) $this->referrerObjectId;
	}

	public function getPriority(): string
	{
		return $this->priority;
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

	public function getHitCount(): int
	{
		return (int) $this->hitCount;
	}

	public function getFirstSeenAt(): \DateTimeImmutable
	{
		return $this->firstSeenAt;
	}

	public function getLastSeenAt(): \DateTimeImmutable
	{
		return $this->lastSeenAt;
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

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'path' => $this->path,
			'referrerPath' => $this->referrerPath,
			'referrerObjectId' => $this->getReferrerObjectId(),
			'priority' => $this->priority,
			'status' => $this->status,
			'hitCount' => $this->getHitCount(),
			'firstSeenAt' => $this->firstSeenAt->format(\DateTimeInterface::ATOM),
			'lastSeenAt' => $this->lastSeenAt->format(\DateTimeInterface::ATOM),
			'resolvedAt' => $this->resolvedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
