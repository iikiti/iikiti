<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_list_memberships')]
#[ORM\UniqueConstraint(name: 'uniq_comm_memberships_list_sub', columns: ['list_id', 'subscriber_id'])]
#[ORM\Index(name: 'idx_comm_memberships_list_status', columns: ['list_id', 'status'])]
#[ORM\Index(name: 'idx_comm_memberships_subscriber', columns: ['subscriber_id'])]
class CommListMembership
{
	public const string STATUS_PENDING = 'pending';
	public const string STATUS_CONFIRMED = 'confirmed';
	public const string STATUS_UNSUBSCRIBED = 'unsubscribed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'list_id', type: Types::BIGINT)]
	private int $listId;

	#[ORM\Column(name: 'subscriber_id', type: Types::BIGINT)]
	private int $subscriberId;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'confirm_token_hash', type: Types::STRING, length: 128, nullable: true)]
	private ?string $confirmTokenHash = null;

	#[ORM\Column(name: 'consent_text_hash', type: Types::STRING, length: 128)]
	private string $consentTextHash;

	#[ORM\Column(name: 'consent_version', type: Types::STRING, length: 32)]
	private string $consentVersion;

	#[ORM\Column(name: 'tracking_consented', type: Types::BOOLEAN)]
	private bool $trackingConsented = false;

	#[ORM\Column(name: 'ip_hash', type: Types::STRING, length: 128, nullable: true)]
	private ?string $ipHash = null;

	#[ORM\Column(name: 'ua_hash', type: Types::STRING, length: 128, nullable: true)]
	private ?string $uaHash = null;

	#[ORM\Column(name: 'source', type: Types::STRING, length: 32)]
	private string $source = 'api';

	#[ORM\Column(name: 'requested_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $requestedAt;

	#[ORM\Column(name: 'confirmed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $confirmedAt = null;

	#[ORM\Column(name: 'unsubscribed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $unsubscribedAt = null;

	public function __construct(
		int $listId,
		int $subscriberId,
		string $consentTextHash,
		string $consentVersion,
		string $source = 'api',
		bool $trackingConsented = false,
	) {
		$this->listId = $listId;
		$this->subscriberId = $subscriberId;
		$this->consentTextHash = $consentTextHash;
		$this->consentVersion = $consentVersion;
		$this->source = $source;
		$this->trackingConsented = $trackingConsented;
		$this->requestedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getListId(): int
	{
		return $this->listId;
	}

	public function getSubscriberId(): int
	{
		return $this->subscriberId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): static
	{
		$this->status = $status;

		return $this;
	}

	public function getConfirmTokenHash(): ?string
	{
		return $this->confirmTokenHash;
	}

	public function setConfirmTokenHash(?string $hash): static
	{
		$this->confirmTokenHash = $hash;

		return $this;
	}

	public function getConsentTextHash(): string
	{
		return $this->consentTextHash;
	}

	public function getConsentVersion(): string
	{
		return $this->consentVersion;
	}

	public function isTrackingConsented(): bool
	{
		return $this->trackingConsented;
	}

	public function setIpHash(?string $ipHash): static
	{
		$this->ipHash = $ipHash;

		return $this;
	}

	public function setUaHash(?string $uaHash): static
	{
		$this->uaHash = $uaHash;

		return $this;
	}

	public function getSource(): string
	{
		return $this->source;
	}

	public function getRequestedAt(): \DateTimeImmutable
	{
		return $this->requestedAt;
	}

	public function getConfirmedAt(): ?\DateTimeImmutable
	{
		return $this->confirmedAt;
	}

	public function markConfirmed(): static
	{
		$this->status = self::STATUS_CONFIRMED;
		$this->confirmTokenHash = null;
		$this->confirmedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	public function getUnsubscribedAt(): ?\DateTimeImmutable
	{
		return $this->unsubscribedAt;
	}

	public function markUnsubscribed(): static
	{
		$this->status = self::STATUS_UNSUBSCRIBED;
		$this->unsubscribedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}
}
