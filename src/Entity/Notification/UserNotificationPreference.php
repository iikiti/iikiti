<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Notification;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Repository\Notification\UserNotificationPreferenceRepository;

/**
 * Per-user notification channel & cadence preference row.
 */
#[ORM\Entity(repositoryClass: UserNotificationPreferenceRepository::class)]
#[ORM\Table(name: 'user_notification_preferences')]
#[ORM\UniqueConstraint(name: 'uniq_user_notif_pref', columns: ['user_id', 'site_id', 'category', 'channel'])]
class UserNotificationPreference
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $category;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $channel;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $cadence;

	#[ORM\Column(name: 'digest_hour_local', type: Types::SMALLINT, options: ['default' => 9])]
	private int $digestHourLocal;

	#[ORM\Column(name: 'digest_day_of_week', type: Types::SMALLINT, options: ['default' => 1])]
	private int $digestDayOfWeek;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $userId,
		int $siteId,
		string $category,
		string $channel,
		NotificationCadence|string $cadence,
		int $digestHourLocal = 9,
		int $digestDayOfWeek = 1,
		?\DateTimeImmutable $updatedAt = null,
	) {
		$this->userId = $userId;
		$this->siteId = $siteId;
		$this->category = $category;
		$this->channel = $channel;
		$this->cadence = $cadence instanceof NotificationCadence ? $cadence->value : $cadence;
		$this->digestHourLocal = max(0, min(23, $digestHourLocal));
		$this->digestDayOfWeek = max(1, min(7, $digestDayOfWeek));
		$this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function getChannel(): string
	{
		return $this->channel;
	}

	public function getCadence(): NotificationCadence
	{
		return NotificationCadence::tryFrom($this->cadence) ?? NotificationCadence::Off;
	}

	public function getCadenceValue(): string
	{
		return $this->cadence;
	}

	public function getDigestHourLocal(): int
	{
		return $this->digestHourLocal;
	}

	public function getDigestDayOfWeek(): int
	{
		return $this->digestDayOfWeek;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function update(NotificationCadence $cadence, int $digestHourLocal, int $digestDayOfWeek): void
	{
		$this->cadence = $cadence->value;
		$this->digestHourLocal = max(0, min(23, $digestHourLocal));
		$this->digestDayOfWeek = max(1, min(7, $digestDayOfWeek));
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
