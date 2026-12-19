<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_resource_blackouts')]
#[ORM\Index(name: 'idx_evt_res_blackout_range', columns: ['site_id', 'resource_id', 'start_at', 'end_at'])]
class ResourceBlackout
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** References object_identity(id) ON DELETE CASCADE. */
	#[ORM\Column(name: 'resource_id', type: Types::BIGINT)]
	private int $resourceId;

	#[ORM\Column(name: 'start_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $startAt;

	#[ORM\Column(name: 'end_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $endAt;

	#[ORM\Column(name: 'reason', type: Types::STRING, length: 255, nullable: true)]
	private ?string $reason;

	public function __construct(
		int $siteId,
		int $resourceId,
		\DateTimeImmutable $startAt,
		\DateTimeImmutable $endAt,
		?string $reason = null,
	) {
		if ($endAt <= $startAt) {
			throw new \InvalidArgumentException('Blackout end time must be after start time.');
		}
		$this->siteId = $siteId;
		$this->resourceId = $resourceId;
		$this->startAt = $startAt->setTimezone(new \DateTimeZone('UTC'));
		$this->endAt = $endAt->setTimezone(new \DateTimeZone('UTC'));
		$this->reason = null !== $reason ? trim($reason) : null;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getResourceId(): int
	{
		return $this->resourceId;
	}

	public function getStartAt(): \DateTimeImmutable
	{
		return $this->startAt;
	}

	public function getEndAt(): \DateTimeImmutable
	{
		return $this->endAt;
	}

	public function getReason(): ?string
	{
		return $this->reason;
	}
}
