<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\WebPush\Repository\WebPushSubscriptionRepository;

#[ORM\Entity(repositoryClass: WebPushSubscriptionRepository::class)]
#[ORM\Table(name: 'web_push_subscriptions')]
#[ORM\UniqueConstraint(name: 'uq_web_push_subscriptions_site_endpoint', columns: ['site_id', 'endpoint_hash'])]
#[ORM\Index(name: 'idx_web_push_subs_site_status_id', columns: ['site_id', 'status', 'id'])]
#[ORM\Index(name: 'idx_web_push_subs_site_user', columns: ['site_id', 'user_id'])]
#[ORM\Index(name: 'idx_web_push_subs_site_locale', columns: ['site_id', 'locale'])]
#[ORM\Index(name: 'idx_web_push_subs_vapid_key', columns: ['vapid_key_id'])]
class WebPushSubscription
{
	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_UNSUBSCRIBED = 'unsubscribed';
	public const string STATUS_EXPIRED = 'expired';
	public const string STATUS_REVOKED = 'revoked';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'vapid_key_id', type: Types::BIGINT, nullable: true)]
	private ?int $vapidKeyId = null;

	#[ORM\Column(name: 'endpoint', type: Types::TEXT)]
	private string $endpoint;

	#[ORM\Column(name: 'endpoint_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $endpointHash;

	#[ORM\Column(name: 'p256dh', type: Types::STRING, length: 128)]
	private string $p256dh;

	#[ORM\Column(name: 'auth_token_encrypted', type: Types::TEXT)]
	private string $authTokenEncrypted;

	#[ORM\Column(name: 'content_encoding', type: Types::STRING, length: 16)]
	private string $contentEncoding = 'aes128gcm';

	#[ORM\Column(name: 'locale', type: Types::STRING, length: 35, nullable: true)]
	private ?string $locale = null;

	/** @var list<string> */
	#[ORM\Column(name: 'consent_categories', type: Types::JSON)]
	private array $consentCategories = [];

	#[ORM\Column(name: 'consent_proof_token', type: Types::STRING, length: 128, nullable: true)]
	private ?string $consentProofToken = null;

	/** @var list<string> */
	#[ORM\Column(name: 'tags', type: Types::JSON)]
	private array $tags = [];

	#[ORM\Column(name: 'user_agent_family', type: Types::STRING, length: 64, nullable: true)]
	private ?string $userAgentFamily = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'failure_count', type: Types::SMALLINT)]
	private int $failureCount = 0;

	#[ORM\Column(name: 'last_success_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastSuccessAt = null;

	#[ORM\Column(name: 'last_failure_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastFailureAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $endpoint,
		string $endpointHash,
		string $p256dh,
		string $authTokenEncrypted,
		?int $vapidKeyId = null,
	) {
		$this->siteId = $siteId;
		$this->endpoint = $endpoint;
		$this->endpointHash = $endpointHash;
		$this->p256dh = $p256dh;
		$this->authTokenEncrypted = $authTokenEncrypted;
		$this->vapidKeyId = $vapidKeyId;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function setUserId(?int $userId): static
	{
		$this->userId = $userId;

		return $this;
	}

	public function getVapidKeyId(): ?int
	{
		return $this->vapidKeyId;
	}

	public function setVapidKeyId(?int $vapidKeyId): static
	{
		$this->vapidKeyId = $vapidKeyId;

		return $this;
	}

	public function getEndpoint(): string
	{
		return $this->endpoint;
	}

	public function getEndpointHash(): string
	{
		return $this->endpointHash;
	}

	public function getP256dh(): string
	{
		return $this->p256dh;
	}

	public function setP256dh(string $p256dh): static
	{
		$this->p256dh = $p256dh;

		return $this;
	}

	public function getAuthTokenEncrypted(): string
	{
		return $this->authTokenEncrypted;
	}

	public function setAuthTokenEncrypted(string $authTokenEncrypted): static
	{
		$this->authTokenEncrypted = $authTokenEncrypted;

		return $this;
	}

	public function getContentEncoding(): string
	{
		return $this->contentEncoding;
	}

	public function getLocale(): ?string
	{
		return $this->locale;
	}

	public function setLocale(?string $locale): static
	{
		$this->locale = $locale;

		return $this;
	}

	/** @return list<string> */
	public function getConsentCategories(): array
	{
		return $this->consentCategories;
	}

	/** @param list<string> $consentCategories */
	public function setConsentCategories(array $consentCategories): static
	{
		$this->consentCategories = array_values(array_unique($consentCategories));

		return $this;
	}

	public function getConsentProofToken(): ?string
	{
		return $this->consentProofToken;
	}

	public function setConsentProofToken(?string $consentProofToken): static
	{
		$this->consentProofToken = $consentProofToken;

		return $this;
	}

	/** @return list<string> */
	public function getTags(): array
	{
		return $this->tags;
	}

	/** @param list<string> $tags */
	public function setTags(array $tags): static
	{
		$this->tags = array_values(array_unique($tags));

		return $this;
	}

	public function getUserAgentFamily(): ?string
	{
		return $this->userAgentFamily;
	}

	public function setUserAgentFamily(?string $userAgentFamily): static
	{
		$this->userAgentFamily = $userAgentFamily;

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

	public function getFailureCount(): int
	{
		return $this->failureCount;
	}

	public function getLastSuccessAt(): ?\DateTimeImmutable
	{
		return $this->lastSuccessAt;
	}

	public function getLastFailureAt(): ?\DateTimeImmutable
	{
		return $this->lastFailureAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
