<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Standalone daily aggregate counter table (`popup_daily_rollups`).
 * Justified as a high-write time-series counter table (same rationale as
 * `experiment_daily_rollups`) in `docs/database-objects.md`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'popup_daily_rollups')]
#[ORM\UniqueConstraint(name: 'uq_popup_rollup_bucket', columns: ['site_id', 'campaign_id', 'variant_key', 'rollup_date'])]
class PopupDailyRollup
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'campaign_id', type: Types::BIGINT)]
	private int $campaignId;

	#[ORM\Column(name: 'variant_key', type: Types::STRING, length: 64)]
	private string $variantKey = 'default';

	#[ORM\Column(name: 'rollup_date', type: Types::DATE_IMMUTABLE)]
	private \DateTimeImmutable $rollupDate;

	#[ORM\Column(type: Types::BIGINT)]
	private int $impressions = 0;

	#[ORM\Column(type: Types::BIGINT)]
	private int $dismissals = 0;

	#[ORM\Column(type: Types::BIGINT)]
	private int $clicks = 0;

	#[ORM\Column(type: Types::BIGINT)]
	private int $conversions = 0;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $campaignId, \DateTimeImmutable $rollupDate, string $variantKey = 'default')
	{
		$this->siteId = $siteId;
		$this->campaignId = $campaignId;
		$this->variantKey = '' !== trim($variantKey) ? trim($variantKey) : 'default';
		$this->rollupDate = $rollupDate;
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCampaignId(): int
	{
		return $this->campaignId;
	}

	public function getVariantKey(): string
	{
		return $this->variantKey;
	}

	public function getRollupDate(): \DateTimeImmutable
	{
		return $this->rollupDate;
	}

	public function getImpressions(): int
	{
		return $this->impressions;
	}

	public function getDismissals(): int
	{
		return $this->dismissals;
	}

	public function getClicks(): int
	{
		return $this->clicks;
	}

	public function getConversions(): int
	{
		return $this->conversions;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
