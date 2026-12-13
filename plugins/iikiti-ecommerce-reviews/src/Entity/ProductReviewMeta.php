<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_product_review_meta')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_review_comment', columns: ['comment_id'])]
#[ORM\UniqueConstraint(name: 'uniq_ecom_review_site_product_author', columns: ['site_id', 'product_id', 'author_key'])]
#[ORM\Index(name: 'idx_ecom_reviews_site_product', columns: ['site_id', 'product_id', 'verified_buyer'])]
class ProductReviewMeta
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'comment_id', type: Types::BIGINT)]
	private int $commentId;

	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId;

	#[ORM\Column(name: 'author_key', type: Types::STRING, length: 64)]
	private string $authorKey;

	#[ORM\Column(type: Types::SMALLINT)]
	private int $rating;

	#[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
	private ?string $title;

	#[ORM\Column(name: 'verified_buyer', type: Types::BOOLEAN)]
	private bool $verifiedBuyer;

	#[ORM\Column(name: 'verified_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $verifiedOrderId;

	#[ORM\Column(name: 'helpful_count', type: Types::INTEGER)]
	private int $helpfulCount = 0;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $commentId,
		int $productId,
		string $authorKey,
		int $rating,
		?string $title = null,
		bool $verifiedBuyer = false,
		?int $verifiedOrderId = null,
	) {
		if ($rating < 1 || $rating > 5) {
			throw new \InvalidArgumentException('Rating must be between 1 and 5.');
		}
		$this->siteId = $siteId;
		$this->commentId = $commentId;
		$this->productId = $productId;
		$this->authorKey = $authorKey;
		$this->rating = $rating;
		$this->title = null !== $title && '' !== trim($title) ? substr(trim($title), 0, 191) : null;
		$this->verifiedBuyer = $verifiedBuyer;
		$this->verifiedOrderId = $verifiedOrderId;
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

	public function getCommentId(): int
	{
		return $this->commentId;
	}

	public function getProductId(): int
	{
		return $this->productId;
	}

	public function getRating(): int
	{
		return $this->rating;
	}

	public function getTitle(): ?string
	{
		return $this->title;
	}

	public function isVerifiedBuyer(): bool
	{
		return $this->verifiedBuyer;
	}

	public function getVerifiedOrderId(): ?int
	{
		return $this->verifiedOrderId;
	}

	public function getHelpfulCount(): int
	{
		return $this->helpfulCount;
	}
}
