<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_drip_enrollments')]
#[ORM\UniqueConstraint(name: 'uniq_comm_drip_campaign_sub', columns: ['campaign_id', 'subscriber_id'])]
class CommDripEnrollment
{
	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_COMPLETED = 'completed';
	public const string STATUS_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'campaign_id', type: Types::BIGINT)]
	private int $campaignId;

	#[ORM\Column(name: 'subscriber_id', type: Types::BIGINT)]
	private int $subscriberId;

	#[ORM\Column(name: 'step_index', type: Types::INTEGER)]
	private int $stepIndex = 0;

	#[ORM\Column(name: 'next_run_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $nextRunAt;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_ACTIVE;

	public function __construct(int $campaignId, int $subscriberId, \DateTimeImmutable $nextRunAt)
	{
		$this->campaignId = $campaignId;
		$this->subscriberId = $subscriberId;
		$this->nextRunAt = $nextRunAt;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getCampaignId(): int
	{
		return $this->campaignId;
	}

	public function getSubscriberId(): int
	{
		return $this->subscriberId;
	}

	public function getStepIndex(): int
	{
		return $this->stepIndex;
	}

	public function advance(int $nextStepIndex, \DateTimeImmutable $nextRunAt): static
	{
		$this->stepIndex = $nextStepIndex;
		$this->nextRunAt = $nextRunAt;

		return $this;
	}

	public function markCompleted(): static
	{
		$this->status = self::STATUS_COMPLETED;

		return $this;
	}

	public function markCancelled(): static
	{
		$this->status = self::STATUS_CANCELLED;

		return $this;
	}
}
