<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Events\Repository\EventRepository;

#[ORM\Entity(repositoryClass: EventRepository::class)]
#[DbObjectDiscriminator('event')]
#[PublishableObject(supportsUnpublish: true, publishOnCreate: false)]
class Event extends DbObject
{
	public const SITE_SPECIFIC = true;

	public const string MODE_OFFLINE = 'offline';
	public const string MODE_ONLINE = 'online';
	public const string MODE_MIXED = 'mixed';

	public const string STATUS_SCHEDULED = 'scheduled';
	public const string STATUS_CANCELLED = 'cancelled';
	public const string STATUS_POSTPONED = 'postponed';
	public const string STATUS_RESCHEDULED = 'rescheduled';
	public const string STATUS_MOVED_ONLINE = 'moved_online';

	/** @var list<string> */
	public const array ATTENDANCE_MODES = [
		self::MODE_OFFLINE,
		self::MODE_ONLINE,
		self::MODE_MIXED,
	];

	/** @var list<string> */
	public const array STATUSES = [
		self::STATUS_SCHEDULED,
		self::STATUS_CANCELLED,
		self::STATUS_POSTPONED,
		self::STATUS_RESCHEDULED,
		self::STATUS_MOVED_ONLINE,
	];

	#[ORM\Column(name: 'evt_slug', type: Types::STRING, length: 191, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'evt_timezone', type: Types::STRING, length: 64, nullable: true)]
	private ?string $timezone = 'UTC';

	#[ORM\Column(name: 'evt_start_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startAt = null;

	#[ORM\Column(name: 'evt_end_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endAt = null;

	#[ORM\Column(name: 'evt_rrule', type: Types::STRING, length: 512, nullable: true)]
	private ?string $rrule = null;

	#[ORM\Column(name: 'evt_attendance_mode', type: Types::STRING, length: 32, nullable: true)]
	private ?string $attendanceMode = self::MODE_OFFLINE;

	#[ORM\Column(name: 'evt_status', type: Types::STRING, length: 32, nullable: true)]
	private ?string $status = self::STATUS_SCHEDULED;

	#[ORM\Column(name: 'evt_venue_name', type: Types::STRING, length: 255, nullable: true)]
	private ?string $venueName = null;

	#[ORM\Column(name: 'evt_online_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $onlineUrl = null;

	#[ORM\Column(name: 'evt_featured_asset_id', type: Types::BIGINT, nullable: true)]
	private ?int $featuredAssetId = null;

	#[ORM\Column(name: 'evt_capacity_total', type: Types::INTEGER, nullable: true)]
	private ?int $capacityTotal = null;

	#[ORM\Column(name: 'evt_is_featured', type: Types::BOOLEAN, nullable: true)]
	private ?bool $isFeatured = false;

	public function __construct()
	{
		$this->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->setCreatorId(0);
	}

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): self
	{
		$this->slug = strtolower(trim($slug));

		return $this;
	}

	public function getTimezone(): string
	{
		return $this->timezone ?? 'UTC';
	}

	public function setTimezone(string $timezone): self
	{
		$tz = trim($timezone);
		// Validate timezone identifier so DST math never throws unexpectedly.
		new \DateTimeZone($tz);
		$this->timezone = $tz;

		return $this;
	}

	public function getStartAt(): ?\DateTimeImmutable
	{
		return $this->startAt;
	}

	public function setStartAt(?\DateTimeImmutable $startAt): self
	{
		$this->startAt = $startAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getEndAt(): ?\DateTimeImmutable
	{
		return $this->endAt;
	}

	public function setEndAt(?\DateTimeImmutable $endAt): self
	{
		$this->endAt = $endAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getRrule(): ?string
	{
		return $this->rrule;
	}

	public function setRrule(?string $rrule): self
	{
		$trimmed = null !== $rrule ? trim($rrule) : null;
		$this->rrule = '' === $trimmed ? null : $trimmed;

		return $this;
	}

	public function getAttendanceMode(): string
	{
		return $this->attendanceMode ?? self::MODE_OFFLINE;
	}

	public function setAttendanceMode(string $mode): self
	{
		if (!in_array($mode, self::ATTENDANCE_MODES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid attendance mode "%s".', $mode));
		}
		$this->attendanceMode = $mode;

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status ?? self::STATUS_SCHEDULED;
	}

	public function setStatus(string $status): self
	{
		if (!in_array($status, self::STATUSES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid event status "%s".', $status));
		}
		$this->status = $status;

		return $this;
	}

	public function getVenueName(): ?string
	{
		return $this->venueName;
	}

	public function setVenueName(?string $venueName): self
	{
		$trimmed = null !== $venueName ? trim($venueName) : null;
		$this->venueName = '' === $trimmed ? null : $trimmed;

		return $this;
	}

	public function getOnlineUrl(): ?string
	{
		return $this->onlineUrl;
	}

	public function setOnlineUrl(?string $onlineUrl): self
	{
		$trimmed = null !== $onlineUrl ? trim($onlineUrl) : null;
		if (null === $trimmed || '' === $trimmed) {
			$this->onlineUrl = null;

			return $this;
		}
		$sanitized = UriHelper::sanitizeWebUrl($trimmed, ['https', 'http'], false);
		if (null === $sanitized) {
			throw new \InvalidArgumentException('Invalid onlineUrl: must be an absolute http(s) URL.');
		}
		$this->onlineUrl = $sanitized;

		return $this;
	}

	public function getFeaturedAssetId(): ?int
	{
		return $this->featuredAssetId;
	}

	public function setFeaturedAssetId(?int $featuredAssetId): self
	{
		$this->featuredAssetId = $featuredAssetId;

		return $this;
	}

	public function getCapacityTotal(): ?int
	{
		return $this->capacityTotal;
	}

	public function setCapacityTotal(?int $capacityTotal): self
	{
		if (null !== $capacityTotal && $capacityTotal < 0) {
			throw new \InvalidArgumentException('Total capacity must be non-negative.');
		}
		$this->capacityTotal = $capacityTotal;

		return $this;
	}

	public function isFeatured(): bool
	{
		return true === $this->isFeatured;
	}

	public function setIsFeatured(bool $isFeatured): self
	{
		$this->isFeatured = $isFeatured;

		return $this;
	}

	public function getTitle(): string
	{
		$raw = $this->getProperties()->get('title')?->getValue();

		return is_string($raw) ? $raw : ($this->slug ?? '');
	}

	public function setTitle(string $title): self
	{
		$this->setProperty('title', trim($title));

		return $this;
	}

	public function getDescription(): string
	{
		$raw = $this->getProperties()->get('description')?->getValue();

		return is_string($raw) ? $raw : '';
	}

	public function setDescription(string $description): self
	{
		$this->setProperty('description', trim($description));

		return $this;
	}

	/**
	 * @return list<string>
	 */
	public function getExdates(): array
	{
		$raw = $this->getProperties()->get('exdates')?->getValue();
		if (!is_array($raw)) {
			return [];
		}

		$out = [];
		foreach ($raw as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return $out;
	}

	/**
	 * @param list<string> $exdates
	 */
	public function setExdates(array $exdates): self
	{
		$this->setProperty('exdates', array_values(array_unique(array_map('trim', $exdates))));

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getVenueAddress(): array
	{
		$raw = $this->getProperties()->get('venue_address')?->getValue();

		return is_array($raw) ? $raw : [];
	}

	/**
	 * @param array<string, mixed> $address
	 */
	public function setVenueAddress(array $address): self
	{
		$this->setProperty('venue_address', $address);

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getOrganizer(): array
	{
		$raw = $this->getProperties()->get('organizer')?->getValue();

		return is_array($raw) ? $raw : [];
	}

	/**
	 * @param array<string, mixed> $organizer
	 */
	public function setOrganizer(array $organizer): self
	{
		$this->setProperty('organizer', $organizer);

		return $this;
	}
}
