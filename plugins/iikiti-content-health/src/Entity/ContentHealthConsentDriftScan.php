<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_consent_drift_scans')]
#[ORM\Index(name: 'idx_ch_drift_scans_site_created', columns: ['site_id', 'created_at'])]
class ContentHealthConsentDriftScan
{
	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_FAILED = 'failed';

	public const TRIGGER_SCHEDULED = 'scheduled';
	public const TRIGGER_MANUAL = 'manual';
	public const TRIGGER_CLI = 'cli';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_QUEUED;

	#[ORM\Column(name: 'trigger_type', type: Types::STRING, length: 24)]
	private string $triggerType = self::TRIGGER_MANUAL;

	#[ORM\Column(name: 'pages_scanned', type: Types::INTEGER)]
	private int $pagesScanned = 0;

	#[ORM\Column(name: 'csp_reports_correlated', type: Types::INTEGER)]
	private int $cspReportsCorrelated = 0;

	#[ORM\Column(name: 'headless_used', type: Types::BOOLEAN)]
	private bool $headlessUsed = false;

	#[ORM\Column(name: 'findings_opened', type: Types::INTEGER)]
	private int $findingsOpened = 0;

	#[ORM\Column(name: 'findings_resolved', type: Types::INTEGER)]
	private int $findingsResolved = 0;

	#[ORM\Column(name: 'error_message', type: Types::TEXT, nullable: true)]
	private ?string $errorMessage = null;

	#[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, string $triggerType = self::TRIGGER_MANUAL)
	{
		$this->siteId = $siteId;
		$this->triggerType = $triggerType;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): void
	{
		$this->status = $status;
	}

	public function getTriggerType(): string
	{
		return $this->triggerType;
	}

	public function getPagesScanned(): int
	{
		return $this->pagesScanned;
	}

	public function setPagesScanned(int $pagesScanned): void
	{
		$this->pagesScanned = $pagesScanned;
	}

	public function getCspReportsCorrelated(): int
	{
		return $this->cspReportsCorrelated;
	}

	public function setCspReportsCorrelated(int $cspReportsCorrelated): void
	{
		$this->cspReportsCorrelated = $cspReportsCorrelated;
	}

	public function isHeadlessUsed(): bool
	{
		return $this->headlessUsed;
	}

	public function setHeadlessUsed(bool $headlessUsed): void
	{
		$this->headlessUsed = $headlessUsed;
	}

	public function getFindingsOpened(): int
	{
		return $this->findingsOpened;
	}

	public function setFindingsOpened(int $findingsOpened): void
	{
		$this->findingsOpened = $findingsOpened;
	}

	public function getFindingsResolved(): int
	{
		return $this->findingsResolved;
	}

	public function setFindingsResolved(int $findingsResolved): void
	{
		$this->findingsResolved = $findingsResolved;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	public function setErrorMessage(?string $errorMessage): void
	{
		$this->errorMessage = $errorMessage;
	}

	public function getStartedAt(): ?\DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function setStartedAt(?\DateTimeImmutable $startedAt): void
	{
		$this->startedAt = $startedAt;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	public function setCompletedAt(?\DateTimeImmutable $completedAt): void
	{
		$this->completedAt = $completedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'status' => $this->status,
			'triggerType' => $this->triggerType,
			'pagesScanned' => $this->pagesScanned,
			'cspReportsCorrelated' => $this->cspReportsCorrelated,
			'headlessUsed' => $this->headlessUsed,
			'findingsOpened' => $this->findingsOpened,
			'findingsResolved' => $this->findingsResolved,
			'errorMessage' => $this->errorMessage,
			'startedAt' => $this->startedAt?->format(\DateTimeInterface::ATOM),
			'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
