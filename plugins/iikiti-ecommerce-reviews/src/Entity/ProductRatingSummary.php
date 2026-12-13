<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_product_rating_summary')]
class ProductRatingSummary
{
	#[ORM\Id]
	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Id]
	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId;

	#[ORM\Column(name: 'approved_count', type: Types::INTEGER)]
	private int $approvedCount = 0;

	#[ORM\Column(name: 'verified_count', type: Types::INTEGER)]
	private int $verifiedCount = 0;

	#[ORM\Column(name: 'rating_sum', type: Types::INTEGER)]
	private int $ratingSum = 0;

	#[ORM\Column(name: 'average_rating', type: Types::DECIMAL, precision: 3, scale: 2)]
	private string $averageRating = '0.00';

	/** @var array<int|string, int> */
	#[ORM\Column(name: 'histogram_json', type: Types::JSON)]
	private array $histogramJson = [];

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, int $productId)
	{
		$this->siteId = $siteId;
		$this->productId = $productId;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getApprovedCount(): int
	{
		return $this->approvedCount;
	}

	public function getVerifiedCount(): int
	{
		return $this->verifiedCount;
	}

	public function getAverageRating(): string
	{
		return $this->averageRating;
	}

	/** @return array<int|string, int> */
	public function getHistogram(): array
	{
		return $this->histogramJson;
	}

	/**
	 * @param array<int|string, int> $histogram
	 */
	public function updateStats(int $approvedCount, int $verifiedCount, int $ratingSum, array $histogram): void
	{
		$this->approvedCount = max(0, $approvedCount);
		$this->verifiedCount = max(0, $verifiedCount);
		$this->ratingSum = max(0, $ratingSum);
		$this->averageRating = $approvedCount > 0 ? number_format($ratingSum / $approvedCount, 2, '.', '') : '0.00';
		$this->histogramJson = $histogram;
		$this->updatedAt = new \DateTimeImmutable();
	}
}
