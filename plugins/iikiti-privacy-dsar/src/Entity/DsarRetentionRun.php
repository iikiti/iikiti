<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\PrivacyDsar\Repository\DsarRetentionRunRepository;

#[ORM\Entity(repositoryClass: DsarRetentionRunRepository::class)]
#[ORM\Table(name: 'dsar_retention_runs')]
class DsarRetentionRun
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId = 0;

	#[ORM\Column(name: 'trigger_type', type: Types::STRING, length: 24)]
	private string $triggerType;

	#[ORM\Column(name: 'dry_run', type: Types::BOOLEAN)]
	private bool $dryRun;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = 'running';

	#[ORM\Column(name: 'policies_evaluated', type: Types::INTEGER)]
	private int $policiesEvaluated = 0;

	#[ORM\Column(name: 'total_deleted', type: Types::INTEGER)]
	private int $totalDeleted = 0;

	#[ORM\Column(name: 'total_anonymized', type: Types::INTEGER)]
	private int $totalAnonymized = 0;

	/** @var list<array<string, mixed>> */
	#[ORM\Column(name: 'summary_json', type: Types::JSON)]
	private array $summaryJson = [];

	#[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $startedAt;

	#[ORM\Column(name: 'finished_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $finishedAt = null;

	public function __construct(int $siteId, string $triggerType, bool $dryRun)
	{
		$this->siteId = $siteId;
		$this->triggerType = $triggerType;
		$this->dryRun = $dryRun;
		$this->startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	/**
	 * @param list<array<string, mixed>> $summary
	 */
	public function complete(int $policiesEvaluated, int $totalDeleted, int $totalAnonymized, array $summary, string $status = 'completed'): self
	{
		$this->policiesEvaluated = $policiesEvaluated;
		$this->totalDeleted = $totalDeleted;
		$this->totalAnonymized = $totalAnonymized;
		$this->summaryJson = $summary;
		$this->status = $status;
		$this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => (int) $this->siteId,
			'triggerType' => $this->triggerType,
			'dryRun' => $this->dryRun,
			'status' => $this->status,
			'policiesEvaluated' => $this->policiesEvaluated,
			'totalDeleted' => $this->totalDeleted,
			'totalAnonymized' => $this->totalAnonymized,
			'summary' => $this->summaryJson,
			'startedAt' => $this->startedAt->format(\DateTimeInterface::ATOM),
			'finishedAt' => $this->finishedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
