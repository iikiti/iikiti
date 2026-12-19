<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_merchandising_rules')]
#[ORM\Index(name: 'idx_ecom_merch_rule_lookup', columns: ['site_id', 'placement', 'enabled', 'priority'])]
class MerchandisingRule
{
	public const PLACEMENT_CART = 'cart';
	public const PLACEMENT_CHECKOUT = 'checkout';
	public const PLACEMENT_POST_PURCHASE = 'post_purchase';

	public const OFFER_CROSS_SELL = 'cross_sell';
	public const OFFER_UPSELL = 'upsell';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'placement', type: Types::STRING, length: 32)]
	private string $placement = self::PLACEMENT_CART;

	#[ORM\Column(name: 'offer_type', type: Types::STRING, length: 32)]
	private string $offerType = self::OFFER_CROSS_SELL;

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 0;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'conditions_json', type: Types::JSON)]
	private array $conditions = [];

	/** @var list<int> */
	#[ORM\Column(name: 'target_variant_ids_json', type: Types::JSON)]
	private array $targetVariantIds = [];

	#[ORM\Column(name: 'discount_bps', type: Types::INTEGER)]
	private int $discountBps = 0;

	#[ORM\Column(name: 'max_recommendations', type: Types::INTEGER)]
	private int $maxRecommendations = 4;

	#[ORM\Column(name: 'headline', type: Types::STRING, length: 191)]
	private string $headline = '';

	#[ORM\Column(name: 'cta_label', type: Types::STRING, length: 96)]
	private string $ctaLabel = 'Add';

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'starts_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startsAt = null;

	#[ORM\Column(name: 'ends_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endsAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $name,
		string $placement = self::PLACEMENT_CART,
		string $offerType = self::OFFER_CROSS_SELL,
	) {
		$this->siteId = $siteId;
		$this->name = mb_substr(trim($name), 0, 191);
		$this->setPlacement($placement);
		$this->setOfferType($offerType);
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

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = mb_substr(trim($name), 0, 191);
		$this->touch();

		return $this;
	}

	public function getPlacement(): string
	{
		return $this->placement;
	}

	public function setPlacement(string $placement): self
	{
		if (!in_array($placement, [self::PLACEMENT_CART, self::PLACEMENT_CHECKOUT, self::PLACEMENT_POST_PURCHASE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid merchandising placement "%s".', $placement));
		}
		$this->placement = $placement;
		$this->touch();

		return $this;
	}

	public function getOfferType(): string
	{
		return $this->offerType;
	}

	public function setOfferType(string $offerType): self
	{
		if (!in_array($offerType, [self::OFFER_CROSS_SELL, self::OFFER_UPSELL], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid merchandising offer type "%s".', $offerType));
		}
		$this->offerType = $offerType;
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

	/**
	 * @return array<string, mixed>
	 */
	public function getConditions(): array
	{
		return $this->conditions;
	}

	/**
	 * @param array<string, mixed> $conditions
	 */
	public function setConditions(array $conditions): self
	{
		$this->conditions = $conditions;
		$this->touch();

		return $this;
	}

	/**
	 * @return list<int>
	 */
	public function getTargetVariantIds(): array
	{
		return $this->targetVariantIds;
	}

	/**
	 * @param list<int> $targetVariantIds
	 */
	public function setTargetVariantIds(array $targetVariantIds): self
	{
		$this->targetVariantIds = array_values(array_unique(array_filter(
			array_map('intval', $targetVariantIds),
			static fn (int $id): bool => $id > 0,
		)));
		$this->touch();

		return $this;
	}

	public function getDiscountBps(): int
	{
		return $this->discountBps;
	}

	public function setDiscountBps(int $discountBps): self
	{
		$this->discountBps = max(0, min(10000, $discountBps));
		$this->touch();

		return $this;
	}

	public function getMaxRecommendations(): int
	{
		return $this->maxRecommendations;
	}

	public function setMaxRecommendations(int $maxRecommendations): self
	{
		$this->maxRecommendations = max(1, min(12, $maxRecommendations));
		$this->touch();

		return $this;
	}

	public function getHeadline(): string
	{
		return $this->headline;
	}

	public function setHeadline(string $headline): self
	{
		$this->headline = mb_substr(trim($headline), 0, 191);
		$this->touch();

		return $this;
	}

	public function getCtaLabel(): string
	{
		return $this->ctaLabel;
	}

	public function setCtaLabel(string $ctaLabel): self
	{
		$trimmed = mb_substr(trim($ctaLabel), 0, 96);
		$this->ctaLabel = '' !== $trimmed ? $trimmed : 'Add';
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

	public function getStartsAt(): ?\DateTimeImmutable
	{
		return $this->startsAt;
	}

	public function setStartsAt(?\DateTimeImmutable $startsAt): self
	{
		$this->startsAt = $startsAt;
		$this->touch();

		return $this;
	}

	public function getEndsAt(): ?\DateTimeImmutable
	{
		return $this->endsAt;
	}

	public function setEndsAt(?\DateTimeImmutable $endsAt): self
	{
		$this->endsAt = $endsAt;
		$this->touch();

		return $this;
	}

	public function isActiveAt(\DateTimeImmutable $now): bool
	{
		if (!$this->enabled) {
			return false;
		}
		if (null !== $this->startsAt && $this->startsAt > $now) {
			return false;
		}
		if (null !== $this->endsAt && $this->endsAt < $now) {
			return false;
		}

		return true;
	}

	public function touch(): void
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
			'name' => $this->name,
			'placement' => $this->placement,
			'offerType' => $this->offerType,
			'priority' => $this->priority,
			'conditions' => $this->conditions,
			'targetVariantIds' => $this->targetVariantIds,
			'discountBps' => $this->discountBps,
			'maxRecommendations' => $this->maxRecommendations,
			'headline' => $this->headline,
			'ctaLabel' => $this->ctaLabel,
			'enabled' => $this->enabled,
			'startsAt' => $this->startsAt?->format(\DateTimeInterface::ATOM),
			'endsAt' => $this->endsAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
