<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_resource_availability')]
#[ORM\Index(name: 'idx_evt_res_avail_lookup', columns: ['site_id', 'resource_id', 'day_of_week'])]
class ResourceAvailabilityRule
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

	/** 0 = Sunday .. 6 = Saturday. */
	#[ORM\Column(name: 'day_of_week', type: Types::SMALLINT)]
	private int $dayOfWeek;

	#[ORM\Column(name: 'start_time', type: Types::STRING, length: 5)]
	private string $startTime;

	#[ORM\Column(name: 'end_time', type: Types::STRING, length: 5)]
	private string $endTime;

	#[ORM\Column(name: 'min_notice_min', type: Types::INTEGER)]
	private int $minNoticeMin = 60;

	#[ORM\Column(name: 'max_advance_days', type: Types::INTEGER)]
	private int $maxAdvanceDays = 90;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	public function __construct(
		int $siteId,
		int $resourceId,
		int $dayOfWeek,
		string $startTime,
		string $endTime,
		int $minNoticeMin = 60,
		int $maxAdvanceDays = 90,
	) {
		if ($dayOfWeek < 0 || $dayOfWeek > 6) {
			throw new \InvalidArgumentException('dayOfWeek must be between 0 (Sunday) and 6 (Saturday).');
		}
		if (1 !== preg_match('/^\d{2}:\d{2}$/', $startTime) || 1 !== preg_match('/^\d{2}:\d{2}$/', $endTime) || $endTime <= $startTime) {
			throw new \InvalidArgumentException('Availability times must be HH:MM with endTime > startTime.');
		}
		$this->siteId = $siteId;
		$this->resourceId = $resourceId;
		$this->dayOfWeek = $dayOfWeek;
		$this->startTime = $startTime;
		$this->endTime = $endTime;
		$this->minNoticeMin = max(0, $minNoticeMin);
		$this->maxAdvanceDays = max(1, min(365, $maxAdvanceDays));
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

	public function getDayOfWeek(): int
	{
		return $this->dayOfWeek;
	}

	public function getStartTime(): string
	{
		return $this->startTime;
	}

	public function getEndTime(): string
	{
		return $this->endTime;
	}

	public function getMinNoticeMin(): int
	{
		return $this->minNoticeMin;
	}

	public function getMaxAdvanceDays(): int
	{
		return $this->maxAdvanceDays;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}
}
