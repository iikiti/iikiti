<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_card_update_tokens')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_sub_card_tok_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_ecom_sub_card_tok_sub', columns: ['subscription_id', 'expires_at'])]
#[ORM\Index(name: 'idx_ecom_sub_card_tok_user', columns: ['user_id'])]
class SubscriptionCardUpdateToken
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $tokenHash;

	#[ORM\Column(name: 'hosted_session_id', type: Types::STRING, length: 191, nullable: true)]
	private ?string $hostedSessionId = null;

	#[ORM\Column(name: 'merchant_reference', type: Types::STRING, length: 191, nullable: true)]
	private ?string $merchantReference = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $usedAt = null;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $subscriptionId,
		int $userId,
		#[\SensitiveParameter]
		string $tokenHash,
		\DateTimeImmutable $expiresAt,
		?\DateTimeImmutable $createdAt = null,
	) {
		$this->siteId = $siteId;
		$this->subscriptionId = $subscriptionId;
		$this->userId = $userId;
		$this->tokenHash = $tokenHash;
		$this->expiresAt = $expiresAt;
		$this->createdAt = $createdAt ?? new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSubscriptionId(): int
	{
		return $this->subscriptionId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function getHostedSessionId(): ?string
	{
		return $this->hostedSessionId;
	}

	public function setHostedSessionId(?string $sessionId): self
	{
		$this->hostedSessionId = null !== $sessionId && '' !== trim($sessionId) ? substr(trim($sessionId), 0, 191) : null;

		return $this;
	}

	public function getMerchantReference(): ?string
	{
		return $this->merchantReference;
	}

	public function setMerchantReference(?string $reference): self
	{
		$this->merchantReference = null !== $reference && '' !== trim($reference) ? substr(trim($reference), 0, 191) : null;

		return $this;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getUsedAt(): ?\DateTimeImmutable
	{
		return $this->usedAt;
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function isUsable(\DateTimeImmutable $now): bool
	{
		return null === $this->usedAt && null === $this->revokedAt && $this->expiresAt >= $now;
	}

	public function markUsed(\DateTimeImmutable $when): self
	{
		$this->usedAt = $when;

		return $this;
	}

	public function revoke(\DateTimeImmutable $when): self
	{
		$this->revokedAt = $when;

		return $this;
	}
}
