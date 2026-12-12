<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_review_states')]
#[ORM\UniqueConstraint(name: 'uq_ch_review_states_site_obj', columns: ['site_id', 'object_type', 'object_id'])]
#[ORM\Index(name: 'idx_ch_review_states_site_due', columns: ['site_id', 'next_review_due_at'])]
class ContentHealthReviewState
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 64)]
	private string $objectType;

	#[ORM\Column(name: 'object_id', type: Types::BIGINT)]
	private int|string $objectId;

	#[ORM\Column(name: 'cadence_override_days', type: Types::INTEGER, nullable: true)]
	private ?int $cadenceOverrideDays = null;

	#[ORM\Column(name: 'assignee_override_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $assigneeOverrideUserId = null;

	#[ORM\Column(name: 'last_reviewed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastReviewedAt = null;

	#[ORM\Column(name: 'last_reviewed_by', type: Types::BIGINT, nullable: true)]
	private int|string|null $lastReviewedBy = null;

	#[ORM\Column(name: 'next_review_due_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $nextReviewDueAt = null;

	#[ORM\Column(name: 'active_workflow_instance_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $activeWorkflowInstanceId = null;

	#[ORM\Column(name: 'last_review_outcome', type: Types::STRING, length: 32, nullable: true)]
	private ?string $lastReviewOutcome = null;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $objectType, int $objectId)
	{
		$this->siteId = $siteId;
		$this->objectType = strtolower(trim($objectType));
		$this->objectId = $objectId;
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function getObjectId(): int
	{
		return (int) $this->objectId;
	}

	public function getCadenceOverrideDays(): ?int
	{
		return $this->cadenceOverrideDays;
	}

	public function setCadenceOverrideDays(?int $v): self
	{
		$this->cadenceOverrideDays = null === $v ? null : max(0, min(3650, $v));

		return $this->touch();
	}

	public function getAssigneeOverrideUserId(): ?int
	{
		return null === $this->assigneeOverrideUserId ? null : (int) $this->assigneeOverrideUserId;
	}

	public function setAssigneeOverrideUserId(?int $v): self
	{
		$this->assigneeOverrideUserId = $v;

		return $this->touch();
	}

	public function getLastReviewedAt(): ?\DateTimeImmutable
	{
		return $this->lastReviewedAt;
	}

	public function setLastReviewedAt(?\DateTimeImmutable $v): self
	{
		$this->lastReviewedAt = $v;

		return $this->touch();
	}

	public function getLastReviewedBy(): ?int
	{
		return null === $this->lastReviewedBy ? null : (int) $this->lastReviewedBy;
	}

	public function setLastReviewedBy(?int $v): self
	{
		$this->lastReviewedBy = $v;

		return $this->touch();
	}

	public function getNextReviewDueAt(): ?\DateTimeImmutable
	{
		return $this->nextReviewDueAt;
	}

	public function setNextReviewDueAt(?\DateTimeImmutable $v): self
	{
		$this->nextReviewDueAt = $v;

		return $this->touch();
	}

	public function getActiveWorkflowInstanceId(): ?int
	{
		return null === $this->activeWorkflowInstanceId ? null : (int) $this->activeWorkflowInstanceId;
	}

	public function setActiveWorkflowInstanceId(?int $v): self
	{
		$this->activeWorkflowInstanceId = $v;

		return $this->touch();
	}

	public function getLastReviewOutcome(): ?string
	{
		return $this->lastReviewOutcome;
	}

	public function setLastReviewOutcome(?string $v): self
	{
		$this->lastReviewOutcome = $v;

		return $this->touch();
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): self
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'objectType' => $this->objectType,
			'objectId' => $this->getObjectId(),
			'cadenceOverrideDays' => $this->cadenceOverrideDays,
			'assigneeOverrideUserId' => $this->getAssigneeOverrideUserId(),
			'lastReviewedAt' => $this->lastReviewedAt?->format(\DateTimeInterface::ATOM),
			'lastReviewedBy' => $this->getLastReviewedBy(),
			'nextReviewDueAt' => $this->nextReviewDueAt?->format(\DateTimeInterface::ATOM),
			'activeWorkflowInstanceId' => $this->getActiveWorkflowInstanceId(),
			'lastReviewOutcome' => $this->lastReviewOutcome,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
