<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_coupons')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_coupon_site_code', columns: ['site_id', 'code_normalized'])]
class CouponCode
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'promotion_id', type: Types::BIGINT)]
	private int $promotionId;

	#[ORM\Column(name: 'code_normalized', type: Types::STRING, length: 64)]
	private string $codeNormalized;

	#[ORM\Column(name: 'max_uses', type: Types::INTEGER, nullable: true)]
	private ?int $maxUses = null;

	#[ORM\Column(name: 'max_uses_per_customer', type: Types::INTEGER, nullable: true)]
	private ?int $maxUsesPerCustomer = null;

	#[ORM\Column(name: 'used_count', type: Types::INTEGER)]
	private int $usedCount = 0;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'starts_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startsAt = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	#[ORM\Column(name: 'require_authenticated_identity', type: Types::BOOLEAN)]
	private bool $requireAuthenticatedIdentity = true;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'restriction_expression_json', type: Types::JSON, nullable: true)]
	private ?array $restrictionExpressionJson = null;

	#[ORM\Column(name: 'allow_stack_with_price_lists', type: Types::BOOLEAN, nullable: true)]
	private ?bool $allowStackWithPriceLists = null;

	public function __construct(int $siteId, int $promotionId, string $code)
	{
		$normalized = self::normalizeCode($code);
		if ('' === $normalized) {
			throw new \InvalidArgumentException('Coupon code cannot be empty.');
		}
		$this->siteId = $siteId;
		$this->promotionId = $promotionId;
		$this->codeNormalized = $normalized;
	}

	public static function normalizeCode(string $code): string
	{
		return substr(strtoupper(trim($code)), 0, 64);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getPromotionId(): int
	{
		return $this->promotionId;
	}

	public function getCodeNormalized(): string
	{
		return $this->codeNormalized;
	}

	public function getMaxUses(): ?int
	{
		return $this->maxUses;
	}

	public function setMaxUses(?int $maxUses): self
	{
		$this->maxUses = null !== $maxUses ? max(1, $maxUses) : null;

		return $this;
	}

	public function getMaxUsesPerCustomer(): ?int
	{
		return $this->maxUsesPerCustomer;
	}

	public function setMaxUsesPerCustomer(?int $maxUsesPerCustomer): self
	{
		$this->maxUsesPerCustomer = null !== $maxUsesPerCustomer ? max(1, $maxUsesPerCustomer) : null;

		return $this;
	}

	public function getUsedCount(): int
	{
		return $this->usedCount;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function getStartsAt(): ?\DateTimeImmutable
	{
		return $this->startsAt;
	}

	public function setStartsAt(?\DateTimeImmutable $startsAt): self
	{
		$this->startsAt = $startsAt;

		return $this;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): self
	{
		$this->expiresAt = $expiresAt;

		return $this;
	}

	public function isRequireAuthenticatedIdentity(): bool
	{
		return $this->requireAuthenticatedIdentity;
	}

	public function setRequireAuthenticatedIdentity(bool $require): self
	{
		$this->requireAuthenticatedIdentity = $require;

		return $this;
	}

	/** @return array<string, mixed>|null */
	public function getRestrictionExpressionJson(): ?array
	{
		return $this->restrictionExpressionJson;
	}

	/** @param array<string, mixed>|null $expression */
	public function setRestrictionExpressionJson(?array $expression): self
	{
		$this->restrictionExpressionJson = $expression;

		return $this;
	}

	public function getAllowStackWithPriceLists(): ?bool
	{
		return $this->allowStackWithPriceLists;
	}

	public function setAllowStackWithPriceLists(?bool $allow): self
	{
		$this->allowStackWithPriceLists = $allow;

		return $this;
	}

	public function resolveStackWithPriceLists(?bool $siteSetting): bool
	{
		return $this->allowStackWithPriceLists ?? $siteSetting ?? false;
	}
}
