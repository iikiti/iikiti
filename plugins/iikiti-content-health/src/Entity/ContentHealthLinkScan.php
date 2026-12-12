<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_link_scans')]
#[ORM\Index(name: 'idx_ch_link_scans_site_created', columns: ['site_id', 'created_at'])]
class ContentHealthLinkScan
{
	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = self::STATUS_QUEUED;

	#[ORM\Column(name: 'trigger_type', type: Types::STRING, length: 16)]
	private string $triggerType = 'scheduled';

	#[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'finished_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $finishedAt = null;

	#[ORM\Column(name: 'sources_scanned', type: Types::INTEGER)]
	private int $sourcesScanned = 0;

	#[ORM\Column(name: 'links_checked', type: Types::INTEGER)]
	private int $linksChecked = 0;

	#[ORM\Column(name: 'broken_count', type: Types::INTEGER)]
	private int $brokenCount = 0;

	#[ORM\Column(name: 'error_message', type: Types::TEXT, nullable: true)]
	private ?string $errorMessage = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, string $triggerType = 'scheduled')
	{
		$this->siteId = $siteId;
		$this->triggerType = $triggerType;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function getTriggerType(): string
	{
		return $this->triggerType;
	}

	public function getStartedAt(): ?\DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function setStartedAt(?\DateTimeImmutable $startedAt): self
	{
		$this->startedAt = $startedAt;

		return $this;
	}

	public function getFinishedAt(): ?\DateTimeImmutable
	{
		return $this->finishedAt;
	}

	public function setFinishedAt(?\DateTimeImmutable $finishedAt): self
	{
		$this->finishedAt = $finishedAt;

		return $this;
	}

	public function getSourcesScanned(): int
	{
		return $this->sourcesScanned;
	}

	public function setSourcesScanned(int $n): self
	{
		$this->sourcesScanned = $n;

		return $this;
	}

	public function getLinksChecked(): int
	{
		return $this->linksChecked;
	}

	public function setLinksChecked(int $n): self
	{
		$this->linksChecked = $n;

		return $this;
	}

	public function getBrokenCount(): int
	{
		return $this->brokenCount;
	}

	public function setBrokenCount(int $n): self
	{
		$this->brokenCount = $n;

		return $this;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	public function setErrorMessage(?string $msg): self
	{
		$this->errorMessage = $msg;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'status' => $this->status,
			'triggerType' => $this->triggerType,
			'startedAt' => $this->startedAt?->format(\DateTimeInterface::ATOM),
			'finishedAt' => $this->finishedAt?->format(\DateTimeInterface::ATOM),
			'sourcesScanned' => $this->sourcesScanned,
			'linksChecked' => $this->linksChecked,
			'brokenCount' => $this->brokenCount,
			'errorMessage' => $this->errorMessage,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
