<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_licenses')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_lic_site_key_hash', columns: ['site_id', 'key_hash'])]
#[ORM\Index(name: 'idx_ecom_lic_site_user_state', columns: ['site_id', 'user_id', 'state'])]
#[ORM\Index(name: 'idx_ecom_lic_site_email', columns: ['site_id', 'customer_email'])]
class License
{
	public const string STATE_ACTIVE = 'active';
	public const string STATE_GRACE_PERIOD = 'grace_period';
	public const string STATE_SUSPENDED = 'suspended';
	public const string STATE_EXPIRED = 'expired';
	public const string STATE_REVOKED = 'revoked';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'policy_id', type: Types::BIGINT)]
	private int $policyId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT, nullable: true)]
	private ?int $orderId;

	#[ORM\Column(name: 'order_item_id', type: Types::BIGINT, nullable: true)]
	private ?int $orderItemId;

	#[ORM\Column(name: 'sequence_index', type: Types::INTEGER)]
	private int $sequenceIndex;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT, nullable: true)]
	private ?int $subscriptionId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId;

	#[ORM\Column(name: 'customer_email', type: Types::STRING, length: 191)]
	private string $customerEmail;

	#[ORM\Column(name: 'key_hash', type: Types::STRING, length: 64)]
	private string $keyHash;

	#[ORM\Column(name: 'hash_key_id', type: Types::STRING, length: 64)]
	private string $hashKeyId;

	#[ORM\Column(name: 'encryption_key_id', type: Types::STRING, length: 64)]
	private string $encryptionKeyId;

	#[ORM\Column(name: 'key_ciphertext', type: Types::TEXT)]
	private string $keyCiphertext;

	#[ORM\Column(name: 'key_last4', type: Types::STRING, length: 4)]
	private string $keyLast4;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $state;

	#[ORM\Column(name: 'max_seats', type: Types::INTEGER, nullable: true)]
	private ?int $maxSeats;

	#[ORM\Column(name: 'active_seats_count', type: Types::INTEGER)]
	private int $activeSeatsCount;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'grace_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $graceUntil;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'entitlements_json', type: Types::JSON)]
	private array $entitlementsJson;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'metadata_json', type: Types::JSON)]
	private array $metadataJson;

	#[ORM\Column(name: 'issued_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $issuedAt;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt;

	#[ORM\Column(name: 'revocation_reason', type: Types::STRING, length: 255, nullable: true)]
	private ?string $revocationReason;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string, mixed> $entitlementsJson
	 * @param array<string, mixed> $metadataJson
	 */
	public function __construct(
		int $siteId,
		int $policyId,
		string $customerEmail,
		string $keyHash,
		string $hashKeyId,
		string $encryptionKeyId,
		string $keyCiphertext,
		string $keyLast4,
		?int $orderId = null,
		?int $orderItemId = null,
		int $sequenceIndex = 0,
		?int $subscriptionId = null,
		?int $userId = null,
		?int $maxSeats = null,
		?\DateTimeImmutable $expiresAt = null,
		array $entitlementsJson = [],
		array $metadataJson = [],
	) {
		$now = new \DateTimeImmutable();
		$this->siteId = $siteId;
		$this->policyId = $policyId;
		$this->orderId = $orderId;
		$this->orderItemId = $orderItemId;
		$this->sequenceIndex = max(0, $sequenceIndex);
		$this->subscriptionId = $subscriptionId;
		$this->userId = $userId;
		$this->customerEmail = strtolower(trim($customerEmail));
		$this->keyHash = $keyHash;
		$this->hashKeyId = $hashKeyId;
		$this->encryptionKeyId = $encryptionKeyId;
		$this->keyCiphertext = $keyCiphertext;
		$this->keyLast4 = strtoupper(substr($keyLast4, -4));
		$this->state = self::STATE_ACTIVE;
		$this->maxSeats = $maxSeats;
		$this->activeSeatsCount = 0;
		$this->expiresAt = $expiresAt;
		$this->graceUntil = null;
		$this->entitlementsJson = $entitlementsJson;
		$this->metadataJson = $metadataJson;
		$this->issuedAt = $now;
		$this->revokedAt = null;
		$this->revocationReason = null;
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

	public function getPolicyId(): int
	{
		return $this->policyId;
	}

	public function getOrderId(): ?int
	{
		return $this->orderId;
	}

	public function getOrderItemId(): ?int
	{
		return $this->orderItemId;
	}

	public function getSequenceIndex(): int
	{
		return $this->sequenceIndex;
	}

	public function getSubscriptionId(): ?int
	{
		return $this->subscriptionId;
	}

	public function setSubscriptionId(?int $subscriptionId): void
	{
		$this->subscriptionId = $subscriptionId;
		$this->touch();
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getCustomerEmail(): string
	{
		return $this->customerEmail;
	}

	public function getKeyHash(): string
	{
		return $this->keyHash;
	}

	public function getHashKeyId(): string
	{
		return $this->hashKeyId;
	}

	public function getEncryptionKeyId(): string
	{
		return $this->encryptionKeyId;
	}

	public function getKeyCiphertext(): string
	{
		return $this->keyCiphertext;
	}

	public function getKeyLast4(): string
	{
		return $this->keyLast4;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): void
	{
		$this->state = $state;
		$this->touch();
	}

	public function getMaxSeats(): ?int
	{
		return $this->maxSeats;
	}

	public function setMaxSeats(?int $maxSeats): void
	{
		$this->maxSeats = null !== $maxSeats && $maxSeats >= 0 ? $maxSeats : null;
		$this->touch();
	}

	public function getActiveSeatsCount(): int
	{
		return $this->activeSeatsCount;
	}

	public function setActiveSeatsCount(int $count): void
	{
		$this->activeSeatsCount = max(0, $count);
		$this->touch();
	}

	public function incrementActiveSeatsCount(): void
	{
		++$this->activeSeatsCount;
		$this->touch();
	}

	public function decrementActiveSeatsCount(): void
	{
		$this->activeSeatsCount = max(0, $this->activeSeatsCount - 1);
		$this->touch();
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): void
	{
		$this->expiresAt = $expiresAt;
		$this->touch();
	}

	public function getGraceUntil(): ?\DateTimeImmutable
	{
		return $this->graceUntil;
	}

	public function setGraceUntil(?\DateTimeImmutable $graceUntil): void
	{
		$this->graceUntil = $graceUntil;
		$this->touch();
	}

	/** @return array<string, mixed> */
	public function getEntitlementsJson(): array
	{
		return $this->entitlementsJson;
	}

	/** @param array<string, mixed> $entitlementsJson */
	public function setEntitlementsJson(array $entitlementsJson): void
	{
		$this->entitlementsJson = $entitlementsJson;
		$this->touch();
	}

	/** @return array<string, mixed> */
	public function getMetadataJson(): array
	{
		return $this->metadataJson;
	}

	/** @param array<string, mixed> $metadataJson */
	public function setMetadataJson(array $metadataJson): void
	{
		$this->metadataJson = $metadataJson;
		$this->touch();
	}

	public function getIssuedAt(): \DateTimeImmutable
	{
		return $this->issuedAt;
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function markRevoked(string $reason): void
	{
		$this->revokedAt = new \DateTimeImmutable();
		$this->revocationReason = substr(trim($reason), 0, 255);
		$this->touch();
	}

	public function getRevocationReason(): ?string
	{
		return $this->revocationReason;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function isExpiredAt(\DateTimeImmutable $now): bool
	{
		if (null === $this->expiresAt) {
			return false;
		}
		if (self::STATE_GRACE_PERIOD === $this->state && null !== $this->graceUntil) {
			return $this->graceUntil < $now;
		}

		return $this->expiresAt < $now;
	}

	public function isUsableAt(\DateTimeImmutable $now): bool
	{
		if (!in_array($this->state, [self::STATE_ACTIVE, self::STATE_GRACE_PERIOD], true)) {
			return false;
		}

		return !$this->isExpiredAt($now);
	}

	public function getMaskedKey(string $prefix = 'LIC'): string
	{
		return sprintf('%s-****-****-****-****-%s', LicensePolicy::normalizePrefix($prefix), $this->keyLast4);
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/**
	 * Masked representation safe for customer portal and admin list views.
	 * Never includes key_hash, key_ciphertext, or plaintext license key.
	 *
	 * @return array<string, mixed>
	 */
	public function toMaskedArray(string $prefix = 'LIC'): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'policyId' => $this->policyId,
			'orderId' => $this->orderId,
			'orderItemId' => $this->orderItemId,
			'sequenceIndex' => $this->sequenceIndex,
			'subscriptionId' => $this->subscriptionId,
			'userId' => $this->userId,
			'customerEmail' => $this->customerEmail,
			'maskedKey' => $this->getMaskedKey($prefix),
			'keyLast4' => $this->keyLast4,
			'state' => $this->state,
			'maxSeats' => $this->maxSeats,
			'activeSeatsCount' => $this->activeSeatsCount,
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'graceUntil' => $this->graceUntil?->format(\DateTimeInterface::ATOM),
			'entitlements' => $this->entitlementsJson,
			'issuedAt' => $this->issuedAt->format(\DateTimeInterface::ATOM),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
			'revocationReason' => $this->revocationReason,
		];
	}

	/**
	 * Minimal representation safe for unauthenticated public activation/verify API responses.
	 * Omits customerEmail, userId, orderId, and all cryptographic material.
	 *
	 * @return array<string, mixed>
	 */
	public function toClientArray(string $prefix = 'LIC'): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'policyId' => $this->policyId,
			'sequenceIndex' => $this->sequenceIndex,
			'subscriptionId' => $this->subscriptionId,
			'maskedKey' => $this->getMaskedKey($prefix),
			'keyLast4' => $this->keyLast4,
			'state' => $this->state,
			'maxSeats' => $this->maxSeats,
			'activeSeatsCount' => $this->activeSeatsCount,
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'graceUntil' => $this->graceUntil?->format(\DateTimeInterface::ATOM),
			'entitlements' => $this->entitlementsJson,
			'issuedAt' => $this->issuedAt->format(\DateTimeInterface::ATOM),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
			'revocationReason' => $this->revocationReason,
		];
	}
}
