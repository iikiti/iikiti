<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_loyalty_tiers')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_loyalty_tier_site_slug', columns: ['site_id', 'slug'])]
#[ORM\UniqueConstraint(name: 'uniq_ecom_loyalty_tier_site_rank', columns: ['site_id', 'rank_order'])]
class LoyaltyTier
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 128)]
	private string $name;

	#[ORM\Column(name: 'rank_order', type: Types::INTEGER)]
	private int $rankOrder;

	#[ORM\Column(name: 'threshold_value', type: Types::BIGINT)]
	private int $thresholdValue;

	#[ORM\Column(name: 'earn_multiplier_bps', type: Types::INTEGER)]
	private int $earnMultiplierBps = 10000;

	#[ORM\Column(name: 'user_group_id', type: Types::BIGINT, nullable: true)]
	private ?int $userGroupId = null;

	/** @var list<string> */
	#[ORM\Column(name: 'benefits_json', type: Types::JSON)]
	private array $benefitsJson = [];

	#[ORM\Column(name: 'is_active', type: Types::BOOLEAN)]
	private bool $isActive = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $slug,
		string $name,
		int $rankOrder,
		int $thresholdValue,
		int $earnMultiplierBps = 10000,
		?int $userGroupId = null,
	) {
		$this->siteId = $siteId;
		$this->slug = strtolower(trim($slug));
		$this->name = trim($name);
		$this->rankOrder = $rankOrder;
		$this->setThresholdValue($thresholdValue);
		$this->setEarnMultiplierBps($earnMultiplierBps);
		$this->userGroupId = $userGroupId;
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

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): self
	{
		$this->slug = strtolower(trim($slug));
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = trim($name);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getRankOrder(): int
	{
		return $this->rankOrder;
	}

	public function setRankOrder(int $rankOrder): self
	{
		$this->rankOrder = $rankOrder;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getThresholdValue(): int
	{
		return $this->thresholdValue;
	}

	public function setThresholdValue(int $thresholdValue): self
	{
		if ($thresholdValue < 0) {
			throw new \InvalidArgumentException('thresholdValue must be >= 0.');
		}
		$this->thresholdValue = $thresholdValue;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getEarnMultiplierBps(): int
	{
		return $this->earnMultiplierBps;
	}

	public function setEarnMultiplierBps(int $earnMultiplierBps): self
	{
		if ($earnMultiplierBps < 10000 || $earnMultiplierBps > 100000) {
			throw new \InvalidArgumentException('earnMultiplierBps must be between 10000 and 100000.');
		}
		$this->earnMultiplierBps = $earnMultiplierBps;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getUserGroupId(): ?int
	{
		return $this->userGroupId;
	}

	public function setUserGroupId(?int $userGroupId): self
	{
		$this->userGroupId = $userGroupId;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	/**
	 * @return list<string>
	 */
	public function getBenefits(): array
	{
		return $this->benefitsJson;
	}

	/**
	 * @param list<string> $benefits
	 */
	public function setBenefits(array $benefits): self
	{
		$this->benefitsJson = array_values(array_filter(array_map('trim', $benefits), static fn (string $b): bool => '' !== $b));
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isActive(): bool
	{
		return $this->isActive;
	}

	public function setIsActive(bool $isActive): self
	{
		$this->isActive = $isActive;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'slug' => $this->slug,
			'name' => $this->name,
			'rankOrder' => $this->rankOrder,
			'thresholdValue' => $this->thresholdValue,
			'earnMultiplierBps' => $this->earnMultiplierBps,
			'userGroupId' => $this->userGroupId,
			'benefits' => $this->benefitsJson,
			'isActive' => $this->isActive,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
