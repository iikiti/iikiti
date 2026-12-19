<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_upsell_offers')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_upsell_offer_token', columns: ['site_id', 'token_hash'])]
#[ORM\Index(name: 'idx_ecom_upsell_offer_cart', columns: ['site_id', 'cart_id'])]
#[ORM\Index(name: 'idx_ecom_upsell_offer_order', columns: ['site_id', 'source_order_id'])]
class UpsellOfferToken
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'rule_id', type: Types::BIGINT)]
	private int $ruleId;

	#[ORM\Column(name: 'placement', type: Types::STRING, length: 32)]
	private string $placement;

	#[ORM\Column(name: 'source_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $sourceOrderId;

	#[ORM\Column(name: 'cart_id', type: Types::BIGINT, nullable: true)]
	private ?int $cartId;

	#[ORM\Column(name: 'target_variant_id', type: Types::BIGINT)]
	private int $targetVariantId;

	#[ORM\Column(name: 'discount_bps', type: Types::INTEGER)]
	private int $discountBps;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64)]
	private string $tokenHash;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'accepted_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $acceptedAt = null;

	#[ORM\Column(name: 'created_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $createdOrderId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $ruleId,
		string $placement,
		int $targetVariantId,
		int $discountBps,
		#[\SensitiveParameter]
		string $tokenHash,
		\DateTimeImmutable $expiresAt,
		?int $sourceOrderId = null,
		?int $cartId = null,
	) {
		$this->siteId = $siteId;
		$this->ruleId = $ruleId;
		$this->placement = $placement;
		$this->targetVariantId = $targetVariantId;
		$this->discountBps = max(0, min(10000, $discountBps));
		$this->tokenHash = $tokenHash;
		$this->expiresAt = $expiresAt;
		$this->sourceOrderId = $sourceOrderId;
		$this->cartId = $cartId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getRuleId(): int
	{
		return $this->ruleId;
	}

	public function getPlacement(): string
	{
		return $this->placement;
	}

	public function getSourceOrderId(): ?int
	{
		return $this->sourceOrderId;
	}

	public function getCartId(): ?int
	{
		return $this->cartId;
	}

	public function setCartId(?int $cartId): self
	{
		$this->cartId = $cartId;

		return $this;
	}

	public function getTargetVariantId(): int
	{
		return $this->targetVariantId;
	}

	public function getDiscountBps(): int
	{
		return $this->discountBps;
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getAcceptedAt(): ?\DateTimeImmutable
	{
		return $this->acceptedAt;
	}

	public function getCreatedOrderId(): ?int
	{
		return $this->createdOrderId;
	}

	public function isExpired(?\DateTimeImmutable $now = null): bool
	{
		return $this->expiresAt <= ($now ?? new \DateTimeImmutable());
	}

	public function isAccepted(): bool
	{
		return null !== $this->acceptedAt;
	}

	public function markAccepted(?int $createdOrderId = null): self
	{
		$this->acceptedAt = new \DateTimeImmutable();
		if (null !== $createdOrderId) {
			$this->createdOrderId = $createdOrderId;
		}

		return $this;
	}

	public function setCreatedOrderId(?int $createdOrderId): self
	{
		$this->createdOrderId = $createdOrderId;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
