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

	#[ORM\Column(name: 'subject', type: Types::STRING, length: 255, nullable: true)]
	private ?string $subject = null;

	#[ORM\Column(name: 'from_email', type: Types::STRING, length: 320, nullable: true)]
	private ?string $fromEmail = null;

	#[ORM\Column(name: 'from_name', type: Types::STRING, length: 255, nullable: true)]
	private ?string $fromName = null;

	#[ORM\Column(name: 'reply_to', type: Types::STRING, length: 320, nullable: true)]
	private ?string $replyTo = null;

	/** @var list<array{address: string, name: string}>|null */
	#[ORM\Column(name: 'recipients_json', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $recipientsJson = null;

	#[ORM\Column(name: 'payload_encrypted', type: Types::TEXT, nullable: true)]
	private ?string $payloadEncrypted = null;

	#[ORM\Column(name: 'payload_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $payloadExpiresAt = null;

	#[ORM\Column(name: 'attempt_count', type: Types::INTEGER, options: ['default' => 0])]
	private int $attemptCount = 0;

	#[ORM\Column(name: 'last_attempt_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastAttemptAt = null;

	#[ORM\Column(name: 'last_error_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $lastErrorCode = null;

	#[ORM\Column(name: 'last_provider_key', type: Types::STRING, length: 32, nullable: true)]
	private ?string $lastProviderKey = null;

	#[ORM\Column(name: 'parent_message_id', type: Types::BIGINT, nullable: true)]
	private ?int $parentMessageId = null;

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

	public function getSubject(): ?string
	{
		return $this->subject;
	}

	public function setSubject(?string $subject): static
	{
		$this->subject = null !== $subject ? mb_substr($subject, 0, 255) : null;

		return $this;
	}

	public function getFromEmail(): ?string
	{
		return $this->fromEmail;
	}

	public function setFromEmail(?string $fromEmail): static
	{
		$this->fromEmail = null !== $fromEmail ? mb_substr($fromEmail, 0, 320) : null;

		return $this;
	}

	public function getFromName(): ?string
	{
		return $this->fromName;
	}

	public function setFromName(?string $fromName): static
	{
		$this->fromName = null !== $fromName ? mb_substr($fromName, 0, 255) : null;

		return $this;
	}

	public function getReplyTo(): ?string
	{
		return $this->replyTo;
	}

	public function setReplyTo(?string $replyTo): static
	{
		$this->replyTo = null !== $replyTo ? mb_substr($replyTo, 0, 320) : null;

		return $this;
	}

	/** @return list<array{address: string, name: string}>|null */
	public function getRecipientsJson(): ?array
	{
		return $this->recipientsJson;
	}

	/** @param list<array{address: string, name: string}>|null $recipientsJson */
	public function setRecipientsJson(?array $recipientsJson): static
	{
		$this->recipientsJson = $recipientsJson;

		return $this;
	}

	public function getPayloadEncrypted(): ?string
	{
		return $this->payloadEncrypted;
	}

	public function setPayloadEncrypted(?string $payloadEncrypted): static
	{
		$this->payloadEncrypted = $payloadEncrypted;

		return $this;
	}

	public function getPayloadExpiresAt(): ?\DateTimeImmutable
	{
		return $this->payloadExpiresAt;
	}

	public function setPayloadExpiresAt(?\DateTimeImmutable $payloadExpiresAt): static
	{
		$this->payloadExpiresAt = $payloadExpiresAt;

		return $this;
	}

	public function hasValidCopy(?\DateTimeImmutable $now = null): bool
	{
		if (null === $this->payloadEncrypted || '' === $this->payloadEncrypted) {
			return false;
		}
		if (null === $this->payloadExpiresAt) {
			return true;
		}

		return $this->payloadExpiresAt > ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
	}

	public function getAttemptCount(): int
	{
		return $this->attemptCount;
	}

	public function setAttemptCount(int $attemptCount): static
	{
		$this->attemptCount = $attemptCount;

		return $this;
	}

	public function getLastAttemptAt(): ?\DateTimeImmutable
	{
		return $this->lastAttemptAt;
	}

	public function setLastAttemptAt(?\DateTimeImmutable $lastAttemptAt): static
	{
		$this->lastAttemptAt = $lastAttemptAt;

		return $this;
	}

	public function getLastErrorCode(): ?string
	{
		return $this->lastErrorCode;
	}

	public function setLastErrorCode(?string $lastErrorCode): static
	{
		$this->lastErrorCode = null !== $lastErrorCode ? mb_substr($lastErrorCode, 0, 64) : null;

		return $this;
	}

	public function getLastProviderKey(): ?string
	{
		return $this->lastProviderKey;
	}

	public function setLastProviderKey(?string $lastProviderKey): static
	{
		$this->lastProviderKey = null !== $lastProviderKey ? mb_substr($lastProviderKey, 0, 32) : null;

		return $this;
	}

	public function getParentMessageId(): ?int
	{
		return $this->parentMessageId;
	}

	public function setParentMessageId(?int $parentMessageId): static
	{
		$this->parentMessageId = $parentMessageId;

		return $this;
	}
}
