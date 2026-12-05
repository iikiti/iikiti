<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'consent_leak_scans')]
#[ORM\Index(name: 'idx_consent_leak_scans_site_started', columns: ['site_id', 'started_at'])]
class ConsentLeakScan
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $mode;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = 'running';

	#[ORM\Column(name: 'urls_scanned', type: Types::INTEGER)]
	private int $urlsScanned = 0;

	/** @var list<string> */
	#[ORM\Column(name: 'simulated_profiles', type: Types::JSON)]
	private array $simulatedProfiles = [];

	/** @var array{critical:int,high:int,medium:int,info:int} */
	#[ORM\Column(name: 'summary_counts', type: Types::JSON)]
	private array $summaryCounts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'info' => 0];

	#[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $startedAt;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	/** @param list<string> $simulatedProfiles */
	public function __construct(int $siteId, string $mode, array $simulatedProfiles = [])
	{
		$this->siteId = $siteId;
		$this->mode = $mode;
		$this->simulatedProfiles = $simulatedProfiles;
		$this->startedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getMode(): string
	{
		return $this->mode;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getUrlsScanned(): int
	{
		return $this->urlsScanned;
	}

	public function setUrlsScanned(int $urlsScanned): void
	{
		$this->urlsScanned = $urlsScanned;
	}

	/** @return list<string> */
	public function getSimulatedProfiles(): array
	{
		return $this->simulatedProfiles;
	}

	/** @return array{critical:int,high:int,medium:int,info:int} */
	public function getSummaryCounts(): array
	{
		return $this->summaryCounts;
	}

	/** @param array{critical:int,high:int,medium:int,info:int} $summaryCounts */
	public function complete(array $summaryCounts): void
	{
		$this->summaryCounts = $summaryCounts;
		$this->status = 'completed';
		$this->completedAt = new \DateTimeImmutable();
	}

	public function fail(): void
	{
		$this->status = 'failed';
		$this->completedAt = new \DateTimeImmutable();
	}

	public function getStartedAt(): \DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'mode' => $this->mode,
			'status' => $this->status,
			'urlsScanned' => $this->urlsScanned,
			'simulatedProfiles' => $this->simulatedProfiles,
			'summaryCounts' => $this->summaryCounts,
			'startedAt' => $this->startedAt->format(\DateTimeInterface::ATOM),
			'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
