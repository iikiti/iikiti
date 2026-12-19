<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_checkin_logs')]
#[ORM\Index(name: 'idx_evt_checkin_site_occ_time', columns: ['site_id', 'occurrence_id', 'scanned_at'])]
class CheckinLog
{
	public const string OUTCOME_SUCCESS = 'success';
	public const string OUTCOME_DUPLICATE = 'duplicate';
	public const string OUTCOME_INVALID = 'invalid';
	public const string OUTCOME_CANCELLED = 'cancelled';
	public const string OUTCOME_WRONG_OCCURRENCE = 'wrong_occurrence';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'ticket_id', type: Types::BIGINT, nullable: true)]
	private ?int $ticketId;

	#[ORM\Column(name: 'occurrence_id', type: Types::BIGINT, nullable: true)]
	private ?int $occurrenceId;

	#[ORM\Column(name: 'scanned_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $scannedByUserId;

	#[ORM\Column(name: 'outcome', type: Types::STRING, length: 32)]
	private string $outcome;

	#[ORM\Column(name: 'device_label', type: Types::STRING, length: 128, nullable: true)]
	private ?string $deviceLabel;

	#[ORM\Column(name: 'scanned_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $scannedAt;

	public function __construct(
		int $siteId,
		?int $ticketId,
		?int $occurrenceId,
		?int $scannedByUserId,
		string $outcome,
		?string $deviceLabel = null,
	) {
		$this->siteId = $siteId;
		$this->ticketId = $ticketId;
		$this->occurrenceId = $occurrenceId;
		$this->scannedByUserId = $scannedByUserId;
		$this->outcome = $outcome;
		$this->deviceLabel = null !== $deviceLabel ? substr(trim($deviceLabel), 0, 128) : null;
		$this->scannedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getTicketId(): ?int
	{
		return $this->ticketId;
	}

	public function getOccurrenceId(): ?int
	{
		return $this->occurrenceId;
	}

	public function getScannedByUserId(): ?int
	{
		return $this->scannedByUserId;
	}

	public function getOutcome(): string
	{
		return $this->outcome;
	}

	public function getDeviceLabel(): ?string
	{
		return $this->deviceLabel;
	}

	public function getScannedAt(): \DateTimeImmutable
	{
		return $this->scannedAt;
	}
}
