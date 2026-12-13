<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'experiment_daily_rollups')]
class ExperimentDailyRollup
{
	public const string CONSENT_COOKIELESS = 'cookieless';
	public const string CONSENT_CONSENTED = 'consented';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'experiment_id', type: Types::BIGINT)]
	private int $experimentId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'goal_id', type: Types::BIGINT, nullable: true)]
	private ?int $goalId = null;

	#[ORM\Column(name: 'bucket_date', type: Types::DATE_IMMUTABLE)]
	private \DateTimeImmutable $bucketDate;

	#[ORM\Column(name: 'consent_state', type: Types::STRING, length: 16)]
	private string $consentState;

	#[ORM\Column(type: Types::BIGINT)]
	private int $exposures = 0;

	#[ORM\Column(name: 'unique_exposures', type: Types::BIGINT)]
	private int $uniqueExposures = 0;

	#[ORM\Column(type: Types::BIGINT)]
	private int $conversions = 0;

	#[ORM\Column(name: 'unique_conversions', type: Types::BIGINT)]
	private int $uniqueConversions = 0;

	#[ORM\Column(name: 'revenue_minor', type: Types::BIGINT)]
	private int $revenueMinor = 0;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3, nullable: true)]
	private ?string $currencyCode = null;

	public function __construct(
		int $siteId,
		int $experimentId,
		int $variantId,
		?int $goalId,
		\DateTimeImmutable $bucketDate,
		string $consentState,
	) {
		$this->siteId = $siteId;
		$this->experimentId = $experimentId;
		$this->variantId = $variantId;
		$this->goalId = $goalId;
		$this->bucketDate = $bucketDate;
		$this->consentState = $consentState;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getExperimentId(): int
	{
		return $this->experimentId;
	}

	public function getVariantId(): int
	{
		return $this->variantId;
	}

	public function getGoalId(): ?int
	{
		return $this->goalId;
	}

	public function getBucketDate(): \DateTimeImmutable
	{
		return $this->bucketDate;
	}

	public function getConsentState(): string
	{
		return $this->consentState;
	}

	public function getExposures(): int
	{
		return $this->exposures;
	}

	public function getUniqueExposures(): int
	{
		return $this->uniqueExposures;
	}

	public function getConversions(): int
	{
		return $this->conversions;
	}

	public function getUniqueConversions(): int
	{
		return $this->uniqueConversions;
	}

	public function getRevenueMinor(): int
	{
		return $this->revenueMinor;
	}

	public function getCurrencyCode(): ?string
	{
		return $this->currencyCode;
	}
}
