<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_messages')]
#[ORM\UniqueConstraint(name: 'uniq_comm_messages_site_idem', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_comm_messages_transport_provider_id', columns: ['transport_id', 'provider_message_id'])]
#[ORM\Index(name: 'idx_comm_messages_site_status_queued', columns: ['site_id', 'status', 'queued_at'])]
#[ORM\Index(name: 'idx_comm_messages_site_recipient_hash', columns: ['site_id', 'recipient_hash'])]
class CommMessage
{
	public const string STATUS_QUEUED = 'queued';
	public const string STATUS_SENT = 'sent';
	public const string STATUS_DELIVERED = 'delivered';
	public const string STATUS_BOUNCED = 'bounced';
	public const string STATUS_COMPLAINED = 'complained';
	public const string STATUS_SUPPRESSED = 'suppressed_by_policy';
	public const string STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'sender_key', type: Types::STRING, length: 64)]
	private string $senderKey;

	#[ORM\Column(name: 'category', type: Types::STRING, length: 24)]
	private string $category;

	#[ORM\Column(name: 'template_revision_id', type: Types::BIGINT, nullable: true)]
	private ?int $templateRevisionId = null;

	#[ORM\Column(name: 'campaign_id', type: Types::BIGINT, nullable: true)]
	private ?int $campaignId = null;

	#[ORM\Column(name: 'recipient', type: Types::STRING, length: 320)]
	private string $recipient;

	#[ORM\Column(name: 'recipient_hash', type: Types::STRING, length: 128)]
	private string $recipientHash;

	#[ORM\Column(name: 'transport_id', type: Types::BIGINT, nullable: true)]
	private ?int $transportId = null;

	#[ORM\Column(name: 'provider_message_id', type: Types::STRING, length: 255, nullable: true)]
	private ?string $providerMessageId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 32)]
	private string $status = self::STATUS_QUEUED;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 160, nullable: true)]
	private ?string $idempotencyKey = null;

	/** @var list<string>|null */
	#[ORM\Column(name: 'links', type: Types::JSON, nullable: true)]
	private ?array $links = null;

	#[ORM\Column(name: 'error', type: Types::STRING, length: 500, nullable: true)]
	private ?string $error = null;

	#[ORM\Column(name: 'queued_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $queuedAt;

	#[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $sentAt = null;

	public function __construct(
		int $siteId,
		string $senderKey,
		string $category,
		string $recipient,
		string $recipientHash,
		?string $idempotencyKey = null,
	) {
		$this->siteId = $siteId;
		$this->senderKey = $senderKey;
		$this->category = $category;
		$this->recipient = $recipient;
		$this->recipientHash = $recipientHash;
		$this->idempotencyKey = $idempotencyKey;
		$this->queuedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSenderKey(): string
	{
		return $this->senderKey;
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function getRecipient(): string
	{
		return $this->recipient;
	}

	public function getRecipientHash(): string
	{
		return $this->recipientHash;
	}

	public function getTransportId(): ?int
	{
		return $this->transportId;
	}

	public function setTransportId(?int $transportId): static
	{
		$this->transportId = $transportId;

		return $this;
	}

	public function getProviderMessageId(): ?string
	{
		return $this->providerMessageId;
	}

	public function setProviderMessageId(?string $providerMessageId): static
	{
		$this->providerMessageId = $providerMessageId;

		return $this;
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

	/** @return list<string>|null */
	public function getLinks(): ?array
	{
		return $this->links;
	}

	/** @param list<string>|null $links */
	public function setLinks(?array $links): static
	{
		$this->links = $links;

		return $this;
	}

	public function getError(): ?string
	{
		return $this->error;
	}

	public function setError(?string $error): static
	{
		$this->error = null !== $error ? mb_substr($error, 0, 500) : null;

		return $this;
	}

	public function markSent(?string $providerMessageId = null): static
	{
		$this->status = self::STATUS_SENT;
		$this->providerMessageId = $providerMessageId;
		$this->sentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}
}
