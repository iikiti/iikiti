<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_loyalty_programs')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_loyalty_program_site', columns: ['site_id'])]
class LoyaltyProgram
{
	public const string TIER_BASIS_POINTS = 'points';
	public const string TIER_BASIS_SPEND_MINOR = 'spend_minor';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = false;

	#[ORM\Column(name: 'points_name', type: Types::STRING, length: 64)]
	private string $pointsName = 'Points';

	#[ORM\Column(name: 'base_currency_code', type: Types::STRING, length: 3)]
	private string $baseCurrencyCode = 'USD';

	#[ORM\Column(name: 'earn_points_per_unit', type: Types::INTEGER)]
	private int $earnPointsPerUnit = 100;

	#[ORM\Column(name: 'redeem_points_per_unit', type: Types::INTEGER)]
	private int $redeemPointsPerUnit = 100;

	#[ORM\Column(name: 'min_redeem_points', type: Types::INTEGER)]
	private int $minRedeemPoints = 100;

	#[ORM\Column(name: 'max_redeem_percent', type: Types::SMALLINT)]
	private int $maxRedeemPercent = 100;

	#[ORM\Column(name: 'earn_on_shipping', type: Types::BOOLEAN)]
	private bool $earnOnShipping = false;

	#[ORM\Column(name: 'earn_on_tax', type: Types::BOOLEAN)]
	private bool $earnOnTax = false;

	#[ORM\Column(name: 'default_expiry_days', type: Types::INTEGER, nullable: true)]
	private ?int $defaultExpiryDays = null;

	#[ORM\Column(name: 'expiry_warning_days', type: Types::INTEGER)]
	private int $expiryWarningDays = 14;

	#[ORM\Column(name: 'tier_basis', type: Types::STRING, length: 16)]
	private string $tierBasis = self::TIER_BASIS_POINTS;

	#[ORM\Column(name: 'tier_evaluation_window_days', type: Types::INTEGER, nullable: true)]
	private ?int $tierEvaluationWindowDays = 365;

	#[ORM\Column(name: 'tier_grace_days', type: Types::INTEGER)]
	private int $tierGraceDays = 30;

	#[ORM\Column(name: 'milestone_signup_points', type: Types::INTEGER)]
	private int $milestoneSignupPoints = 0;

	#[ORM\Column(name: 'milestone_first_order_points', type: Types::INTEGER)]
	private int $milestoneFirstOrderPoints = 0;

	#[ORM\Column(name: 'verified_review_points', type: Types::INTEGER)]
	private int $verifiedReviewPoints = 0;

	#[ORM\Column(name: 'birthday_points', type: Types::INTEGER)]
	private int $birthdayPoints = 0;

	#[ORM\Column(name: 'birthday_min_account_age_days', type: Types::INTEGER)]
	private int $birthdayMinAccountAgeDays = 30;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $baseCurrencyCode = 'USD')
	{
		$this->siteId = $siteId;
		$this->baseCurrencyCode = strtoupper(trim($baseCurrencyCode));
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

	public function getPointsName(): string
	{
		return $this->pointsName;
	}

	public function setPointsName(string $pointsName): self
	{
		$trimmed = trim($pointsName);
		$this->pointsName = '' !== $trimmed ? substr($trimmed, 0, 64) : 'Points';
		$this->touch();

		return $this;
	}

	public function getBaseCurrencyCode(): string
	{
		return $this->baseCurrencyCode;
	}

	public function setBaseCurrencyCode(string $baseCurrencyCode): self
	{
		$this->baseCurrencyCode = strtoupper(trim($baseCurrencyCode));
		$this->touch();

		return $this;
	}

	public function getEarnPointsPerUnit(): int
	{
		return $this->earnPointsPerUnit;
	}

	public function setEarnPointsPerUnit(int $earnPointsPerUnit): self
	{
		if ($earnPointsPerUnit < 0) {
			throw new \InvalidArgumentException('earnPointsPerUnit must be >= 0.');
		}
		$this->earnPointsPerUnit = $earnPointsPerUnit;
		$this->touch();

		return $this;
	}

	public function getRedeemPointsPerUnit(): int
	{
		return $this->redeemPointsPerUnit;
	}

	public function setRedeemPointsPerUnit(int $redeemPointsPerUnit): self
	{
		if ($redeemPointsPerUnit <= 0) {
			throw new \InvalidArgumentException('redeemPointsPerUnit must be > 0.');
		}
		$this->redeemPointsPerUnit = $redeemPointsPerUnit;
		$this->touch();

		return $this;
	}

	public function getMinRedeemPoints(): int
	{
		return $this->minRedeemPoints;
	}

	public function setMinRedeemPoints(int $minRedeemPoints): self
	{
		if ($minRedeemPoints < 0) {
			throw new \InvalidArgumentException('minRedeemPoints must be >= 0.');
		}
		$this->minRedeemPoints = $minRedeemPoints;
		$this->touch();

		return $this;
	}

	public function getMaxRedeemPercent(): int
	{
		return $this->maxRedeemPercent;
	}

	public function setMaxRedeemPercent(int $maxRedeemPercent): self
	{
		if ($maxRedeemPercent < 1 || $maxRedeemPercent > 100) {
			throw new \InvalidArgumentException('maxRedeemPercent must be between 1 and 100.');
		}
		$this->maxRedeemPercent = $maxRedeemPercent;
		$this->touch();

		return $this;
	}

	public function isEarnOnShipping(): bool
	{
		return $this->earnOnShipping;
	}

	public function setEarnOnShipping(bool $earnOnShipping): self
	{
		$this->earnOnShipping = $earnOnShipping;
		$this->touch();

		return $this;
	}

	public function isEarnOnTax(): bool
	{
		return $this->earnOnTax;
	}

	public function setEarnOnTax(bool $earnOnTax): self
	{
		$this->earnOnTax = $earnOnTax;
		$this->touch();

		return $this;
	}

	public function getDefaultExpiryDays(): ?int
	{
		return $this->defaultExpiryDays;
	}

	public function setDefaultExpiryDays(?int $defaultExpiryDays): self
	{
		if (null !== $defaultExpiryDays && $defaultExpiryDays <= 0) {
			throw new \InvalidArgumentException('defaultExpiryDays must be null or > 0.');
		}
		$this->defaultExpiryDays = $defaultExpiryDays;
		$this->touch();

		return $this;
	}

	public function getExpiryWarningDays(): int
	{
		return $this->expiryWarningDays;
	}

	public function setExpiryWarningDays(int $expiryWarningDays): self
	{
		if ($expiryWarningDays < 0) {
			throw new \InvalidArgumentException('expiryWarningDays must be >= 0.');
		}
		$this->expiryWarningDays = $expiryWarningDays;
		$this->touch();

		return $this;
	}

	public function getTierBasis(): string
	{
		return $this->tierBasis;
	}

	public function setTierBasis(string $tierBasis): self
	{
		if (!in_array($tierBasis, [self::TIER_BASIS_POINTS, self::TIER_BASIS_SPEND_MINOR], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid tier basis "%s".', $tierBasis));
		}
		$this->tierBasis = $tierBasis;
		$this->touch();

		return $this;
	}

	public function getTierEvaluationWindowDays(): ?int
	{
		return $this->tierEvaluationWindowDays;
	}

	public function setTierEvaluationWindowDays(?int $tierEvaluationWindowDays): self
	{
		if (null !== $tierEvaluationWindowDays && $tierEvaluationWindowDays <= 0) {
			throw new \InvalidArgumentException('tierEvaluationWindowDays must be null or > 0.');
		}
		$this->tierEvaluationWindowDays = $tierEvaluationWindowDays;
		$this->touch();

		return $this;
	}

	public function getTierGraceDays(): int
	{
		return $this->tierGraceDays;
	}

	public function setTierGraceDays(int $tierGraceDays): self
	{
		if ($tierGraceDays < 0) {
			throw new \InvalidArgumentException('tierGraceDays must be >= 0.');
		}
		$this->tierGraceDays = $tierGraceDays;
		$this->touch();

		return $this;
	}

	public function getMilestoneSignupPoints(): int
	{
		return $this->milestoneSignupPoints;
	}

	public function setMilestoneSignupPoints(int $milestoneSignupPoints): self
	{
		$this->milestoneSignupPoints = max(0, $milestoneSignupPoints);
		$this->touch();

		return $this;
	}

	public function getMilestoneFirstOrderPoints(): int
	{
		return $this->milestoneFirstOrderPoints;
	}

	public function setMilestoneFirstOrderPoints(int $milestoneFirstOrderPoints): self
	{
		$this->milestoneFirstOrderPoints = max(0, $milestoneFirstOrderPoints);
		$this->touch();

		return $this;
	}

	public function getVerifiedReviewPoints(): int
	{
		return $this->verifiedReviewPoints;
	}

	public function setVerifiedReviewPoints(int $verifiedReviewPoints): self
	{
		$this->verifiedReviewPoints = max(0, $verifiedReviewPoints);
		$this->touch();

		return $this;
	}

	public function getBirthdayPoints(): int
	{
		return $this->birthdayPoints;
	}

	public function setBirthdayPoints(int $birthdayPoints): self
	{
		$this->birthdayPoints = max(0, $birthdayPoints);
		$this->touch();

		return $this;
	}

	public function getBirthdayMinAccountAgeDays(): int
	{
		return $this->birthdayMinAccountAgeDays;
	}

	public function setBirthdayMinAccountAgeDays(int $birthdayMinAccountAgeDays): self
	{
		$this->birthdayMinAccountAgeDays = max(0, $birthdayMinAccountAgeDays);
		$this->touch();

		return $this;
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
			'enabled' => $this->enabled,
			'pointsName' => $this->pointsName,
			'baseCurrencyCode' => $this->baseCurrencyCode,
			'earnPointsPerUnit' => $this->earnPointsPerUnit,
			'redeemPointsPerUnit' => $this->redeemPointsPerUnit,
			'minRedeemPoints' => $this->minRedeemPoints,
			'maxRedeemPercent' => $this->maxRedeemPercent,
			'earnOnShipping' => $this->earnOnShipping,
			'earnOnTax' => $this->earnOnTax,
			'defaultExpiryDays' => $this->defaultExpiryDays,
			'expiryWarningDays' => $this->expiryWarningDays,
			'tierBasis' => $this->tierBasis,
			'tierEvaluationWindowDays' => $this->tierEvaluationWindowDays,
			'tierGraceDays' => $this->tierGraceDays,
			'milestoneSignupPoints' => $this->milestoneSignupPoints,
			'milestoneFirstOrderPoints' => $this->milestoneFirstOrderPoints,
			'verifiedReviewPoints' => $this->verifiedReviewPoints,
			'birthdayPoints' => $this->birthdayPoints,
			'birthdayMinAccountAgeDays' => $this->birthdayMinAccountAgeDays,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
