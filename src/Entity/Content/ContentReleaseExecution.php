<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Content\ContentReleaseExecutionRepository;

/**
 * Operational execution/rollback ledger for a {@see \iikiti\CMS\Entity\Object\ContentRelease},
 * tracking atomic publish/rollback runs, per-item outcomes, DBAL lease claiming,
 * and exponential retry backoff for scheduled executions.
 */
#[ORM\Entity(repositoryClass: ContentReleaseExecutionRepository::class)]
#[ORM\Table(name: 'content_release_executions')]
#[ORM\Index(name: 'idx_cre_release_created', columns: ['release_id', 'started_at'])]
#[ORM\Index(name: 'idx_cre_due_claim', columns: ['status', 'claimed_until', 'next_retry_at'])]
class ContentReleaseExecution
{
	public const ACTION_PUBLISH = 'publish';
	public const ACTION_ROLLBACK = 'rollback';

	public const STATUS_RUNNING = 'running';
	public const STATUS_SUCCEEDED = 'succeeded';
	public const STATUS_FAILED = 'failed';
	public const STATUS_ROLLED_BACK = 'rolled_back';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'release_id', type: Types::BIGINT)]
	private int|string $releaseId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'action', type: Types::STRING, length: 16)]
	private string $action;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_RUNNING;

	#[ORM\Column(name: 'actor_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $actorId = null;

	#[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $startedAt;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	/** @var list<array<string, mixed>> */
	#[ORM\Column(name: 'item_results_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $itemResults = [];

	#[ORM\Column(name: 'error_message', type: Types::TEXT, nullable: true)]
	private ?string $errorMessage = null;

	#[ORM\Column(name: 'claimed_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $claimedUntil = null;

	#[ORM\Column(name: 'attempts', type: Types::SMALLINT, options: ['default' => 0])]
	private int $attempts = 0;

	#[ORM\Column(name: 'next_retry_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $nextRetryAt = null;

	public function __construct(
		int|string $releaseId,
		int|string $siteId,
		string $action,
		int|string|null $actorId = null,
		?\DateTimeImmutable $startedAt = null,
	) {
		$this->releaseId = $releaseId;
		$this->siteId = $siteId;
		$this->action = $action;
		$this->actorId = $actorId;
		$this->startedAt = ($startedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getReleaseId(): int
	{
		return (int) $this->releaseId;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getAction(): string
	{
		return $this->action;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getActorId(): ?int
	{
		return null !== $this->actorId ? (int) $this->actorId : null;
	}

	public function getStartedAt(): \DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	/** @return list<array<string, mixed>> */
	public function getItemResults(): array
	{
		return $this->itemResults;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	public function getClaimedUntil(): ?\DateTimeImmutable
	{
		return $this->claimedUntil;
	}

	public function getAttempts(): int
	{
		return $this->attempts;
	}

	public function getNextRetryAt(): ?\DateTimeImmutable
	{
		return $this->nextRetryAt;
	}

	/** @param list<array<string, mixed>> $itemResults */
	public function markSucceeded(array $itemResults, ?\DateTimeImmutable $completedAt = null): void
	{
		$this->status = self::STATUS_SUCCEEDED;
		$this->itemResults = $itemResults;
		$this->errorMessage = null;
		$this->completedAt = ($completedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
	}

	/** @param list<array<string, mixed>> $itemResults */
	public function markFailed(string $errorMessage, array $itemResults = [], ?\DateTimeImmutable $completedAt = null): void
	{
		$this->status = self::STATUS_FAILED;
		$this->errorMessage = mb_substr($errorMessage, 0, 4000);
		$this->itemResults = $itemResults;
		$this->completedAt = ($completedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
	}

	public function setRetryState(int $attempts, ?\DateTimeImmutable $nextRetryAt, ?\DateTimeImmutable $claimedUntil = null): void
	{
		$this->attempts = $attempts;
		$this->nextRetryAt = $nextRetryAt?->setTimezone(new \DateTimeZone('UTC'));
		$this->claimedUntil = $claimedUntil?->setTimezone(new \DateTimeZone('UTC'));
	}
}
