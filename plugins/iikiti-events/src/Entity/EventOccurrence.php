<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Url\UriHelper;

#[ORM\Entity]
#[ORM\Table(name: 'events_occurrences')]
#[ORM\UniqueConstraint(name: 'uniq_evt_occ_event_key', columns: ['event_id', 'occurrence_key'])]
#[ORM\Index(name: 'idx_evt_occ_site_start_status', columns: ['site_id', 'start_at', 'status'])]
class EventOccurrence
{
	public const string STATUS_SCHEDULED = 'scheduled';
	public const string STATUS_CANCELLED = 'cancelled';
	public const string STATUS_POSTPONED = 'postponed';
	public const string STATUS_RESCHEDULED = 'rescheduled';
	public const string STATUS_MOVED_ONLINE = 'moved_online';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** References object_identity(id) ON DELETE CASCADE. */
	#[ORM\Column(name: 'event_id', type: Types::BIGINT)]
	private int $eventId;

	#[ORM\Column(name: 'occurrence_key', type: Types::STRING, length: 32)]
	private string $occurrenceKey;

	#[ORM\Column(name: 'start_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $startAt;

	#[ORM\Column(name: 'end_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $endAt;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 32)]
	private string $status = self::STATUS_SCHEDULED;

	#[ORM\Column(name: 'is_override', type: Types::BOOLEAN)]
	private bool $isOverride = false;

	#[ORM\Column(name: 'capacity_override', type: Types::INTEGER, nullable: true)]
	private ?int $capacityOverride = null;

	#[ORM\Column(name: 'online_url_override', type: Types::STRING, length: 512, nullable: true)]
	private ?string $onlineUrlOverride = null;

	#[ORM\Column(name: 'venue_override', type: Types::STRING, length: 255, nullable: true)]
	private ?string $venueOverride = null;

	public function __construct(
		int $siteId,
		int $eventId,
		string $occurrenceKey,
		\DateTimeImmutable $startAt,
		\DateTimeImmutable $endAt,
	) {
		$this->siteId = $siteId;
		$this->eventId = $eventId;
		$this->occurrenceKey = $occurrenceKey;
		$this->startAt = $startAt->setTimezone(new \DateTimeZone('UTC'));
		$this->endAt = $endAt->setTimezone(new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getEventId(): int
	{
		return $this->eventId;
	}

	public function getOccurrenceKey(): string
	{
		return $this->occurrenceKey;
	}

	public function getStartAt(): \DateTimeImmutable
	{
		return $this->startAt;
	}

	public function setStartAt(\DateTimeImmutable $startAt): self
	{
		$this->startAt = $startAt->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getEndAt(): \DateTimeImmutable
	{
		return $this->endAt;
	}

	public function setEndAt(\DateTimeImmutable $endAt): self
	{
		$this->endAt = $endAt->setTimezone(new \DateTimeZone('UTC'));

		return $this;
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

	public function isOverride(): bool
	{
		return $this->isOverride;
	}

	public function setIsOverride(bool $isOverride): self
	{
		$this->isOverride = $isOverride;

		return $this;
	}

	public function getCapacityOverride(): ?int
	{
		return $this->capacityOverride;
	}

	public function setCapacityOverride(?int $capacityOverride): self
	{
		$this->capacityOverride = $capacityOverride;

		return $this;
	}

	public function getOnlineUrlOverride(): ?string
	{
		return $this->onlineUrlOverride;
	}

	public function setOnlineUrlOverride(?string $onlineUrlOverride): self
	{
		$trimmed = null !== $onlineUrlOverride ? trim($onlineUrlOverride) : null;
		if (null === $trimmed || '' === $trimmed) {
			$this->onlineUrlOverride = null;

			return $this;
		}
		$sanitized = UriHelper::sanitizeWebUrl($trimmed, ['https', 'http'], false);
		if (null === $sanitized) {
			throw new \InvalidArgumentException('Invalid onlineUrlOverride: must be an absolute http(s) URL.');
		}
		$this->onlineUrlOverride = $sanitized;

		return $this;
	}

	public function getVenueOverride(): ?string
	{
		return $this->venueOverride;
	}

	public function setVenueOverride(?string $venueOverride): self
	{
		$this->venueOverride = $venueOverride;

		return $this;
	}
}
