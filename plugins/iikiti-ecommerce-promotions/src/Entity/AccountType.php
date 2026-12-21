<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * General-purpose customer AccountType supporting both B2C (e.g., Premium Membership,
 * VIP tier, employee discount) and B2B (e.g., Wholesale Tier 1, Distributor) accounts.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_account_types')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_account_type_site_code', columns: ['site_id', 'code'])]
#[ORM\Index(name: 'idx_ecom_account_type_lookup', columns: ['site_id', 'enabled', 'priority'])]
#[ORM\Index(name: 'idx_ecom_account_type_group', columns: ['site_id', 'user_group_id'])]
class AccountType
{
	public const string SEGMENT_B2C = 'b2c';
	public const string SEGMENT_B2B = 'b2b';
	public const string SEGMENT_ANY = 'any';

	public const string STACK_FALLBACK_ONLY = 'fallback_only';
	public const string STACK_BEST_PRICE = 'best_price';
	public const string STACK_ON_PRICE_LIST = 'stack_on_price_list';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 64)]
	private string $code;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'description', type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(name: 'segment', type: Types::STRING, length: 16)]
	private string $segment = self::SEGMENT_ANY;

	#[ORM\Column(name: 'badge_label', type: Types::STRING, length: 64, nullable: true)]
	private ?string $badgeLabel = null;

	#[ORM\Column(name: 'user_group_id', type: Types::BIGINT, nullable: true)]
	private ?int $userGroupId = null;

	#[ORM\Column(name: 'default_discount_bps', type: Types::INTEGER)]
	private int $defaultDiscountBps = 0;

	#[ORM\Column(name: 'discount_stacking_mode', type: Types::STRING, length: 32)]
	private string $discountStackingMode = self::STACK_FALLBACK_ONLY;

	#[ORM\Column(name: 'allow_coupons', type: Types::BOOLEAN)]
	private bool $allowCoupons = true;

	#[ORM\Column(name: 'tax_exempt_eligible', type: Types::BOOLEAN)]
	private bool $taxExemptEligible = false;

	#[ORM\Column(name: 'selectable_on_application', type: Types::BOOLEAN)]
	private bool $selectableOnApplication = false;

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 0;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $code,
		string $name,
		string $segment = self::SEGMENT_ANY,
		int $defaultDiscountBps = 0,
		string $discountStackingMode = self::STACK_FALLBACK_ONLY,
	) {
		$normalizedCode = strtolower(trim($code));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $normalizedCode)) {
			throw new \InvalidArgumentException('AccountType code must match ^[a-z0-9][a-z0-9_-]{1,63}$.');
		}
		$this->siteId = $siteId;
		$this->code = $normalizedCode;
		$this->setName($name);
		$this->setSegment($segment);
		$this->setDefaultDiscountBps($defaultDiscountBps);
		$this->setDiscountStackingMode($discountStackingMode);
		$now = new \DateTimeImmutable();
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

	public function getCode(): string
	{
		return $this->code;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$trimmed = substr(trim($name), 0, 120);
		if ('' === $trimmed) {
			throw new \InvalidArgumentException('AccountType name cannot be empty.');
		}
		$this->name = $trimmed;
		$this->touch();

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): self
	{
		$trimmed = null !== $description ? trim($description) : null;
		$this->description = (null === $trimmed || '' === $trimmed) ? null : $trimmed;
		$this->touch();

		return $this;
	}

	public function getSegment(): string
	{
		return $this->segment;
	}

	public function setSegment(string $segment): self
	{
		$normalized = strtolower(trim($segment));
		if (!in_array($normalized, [self::SEGMENT_B2C, self::SEGMENT_B2B, self::SEGMENT_ANY], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid account type segment "%s".', $segment));
		}
		$this->segment = $normalized;
		$this->touch();

		return $this;
	}

	public function getBadgeLabel(): ?string
	{
		return $this->badgeLabel;
	}

	public function setBadgeLabel(?string $badgeLabel): self
	{
		$trimmed = null !== $badgeLabel ? trim($badgeLabel) : null;
		$this->badgeLabel = (null === $trimmed || '' === $trimmed) ? null : substr($trimmed, 0, 64);
		$this->touch();

		return $this;
	}

	public function getUserGroupId(): ?int
	{
		return $this->userGroupId;
	}

	public function setUserGroupId(?int $userGroupId): self
	{
		$this->userGroupId = null !== $userGroupId && $userGroupId > 0 ? $userGroupId : null;
		$this->touch();

		return $this;
	}

	public function getDefaultDiscountBps(): int
	{
		return $this->defaultDiscountBps;
	}

	public function setDefaultDiscountBps(int $bps): self
	{
		if ($bps < 0 || $bps > 10000) {
			throw new \InvalidArgumentException('defaultDiscountBps must be between 0 and 10000.');
		}
		$this->defaultDiscountBps = $bps;
		$this->touch();

		return $this;
	}

	public function getDiscountStackingMode(): string
	{
		return $this->discountStackingMode;
	}

	public function setDiscountStackingMode(string $mode): self
	{
		if (!in_array($mode, [self::STACK_FALLBACK_ONLY, self::STACK_BEST_PRICE, self::STACK_ON_PRICE_LIST], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid discountStackingMode "%s".', $mode));
		}
		$this->discountStackingMode = $mode;
		$this->touch();

		return $this;
	}

	public function isAllowCoupons(): bool
	{
		return $this->allowCoupons;
	}

	public function setAllowCoupons(bool $allow): self
	{
		$this->allowCoupons = $allow;
		$this->touch();

		return $this;
	}

	public function isTaxExemptEligible(): bool
	{
		return $this->taxExemptEligible;
	}

	public function setTaxExemptEligible(bool $eligible): self
	{
		$this->taxExemptEligible = $eligible;
		$this->touch();

		return $this;
	}

	public function isSelectableOnApplication(): bool
	{
		return $this->selectableOnApplication;
	}

	public function setSelectableOnApplication(bool $selectable): self
	{
		$this->selectableOnApplication = $selectable;
		$this->touch();

		return $this;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = $priority;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->touch();

		return $this;
	}

	public function isB2bEligible(): bool
	{
		return in_array($this->segment, [self::SEGMENT_B2B, self::SEGMENT_ANY], true);
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'code' => $this->code,
			'name' => $this->name,
			'description' => $this->description,
			'segment' => $this->segment,
			'badgeLabel' => $this->badgeLabel,
			'userGroupId' => $this->userGroupId,
			'defaultDiscountBps' => $this->defaultDiscountBps,
			'discountStackingMode' => $this->discountStackingMode,
			'allowCoupons' => $this->allowCoupons,
			'taxExemptEligible' => $this->taxExemptEligible,
			'selectableOnApplication' => $this->selectableOnApplication,
			'priority' => $this->priority,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
