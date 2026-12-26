<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'brand_portal_review_feedback')]
#[ORM\Index(name: 'idx_bp_feedback_share_asset', columns: ['share_link_id', 'asset_id'])]
#[ORM\Index(name: 'idx_bp_feedback_email', columns: ['reviewer_email'])]
class BrandReviewFeedback
{
	public const DECISION_COMMENT = 'comment';
	public const DECISION_APPROVED = 'approved';
	public const DECISION_CHANGES_REQUESTED = 'changes_requested';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	/** @phpstan-ignore property.unusedType */
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'share_link_id', type: Types::BIGINT)]
	private int $shareLinkId;

	#[ORM\Column(name: 'asset_id', type: Types::BIGINT)]
	private int $assetId;

	#[ORM\Column(name: 'reviewer_name', type: Types::STRING, length: 160)]
	private string $reviewerName;

	#[ORM\Column(name: 'reviewer_email', type: Types::STRING, length: 255)]
	private string $reviewerEmail;

	#[ORM\Column(name: 'decision', type: Types::STRING, length: 24)]
	private string $decision = self::DECISION_COMMENT;

	#[ORM\Column(name: 'comment', type: Types::TEXT)]
	private string $comment;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $shareLinkId,
		int $assetId,
		string $reviewerName,
		string $reviewerEmail,
		string $decision,
		string $comment,
	) {
		$this->siteId = $siteId;
		$this->shareLinkId = $shareLinkId;
		$this->assetId = $assetId;
		$this->reviewerName = mb_substr(trim($reviewerName), 0, 160);
		$this->reviewerEmail = mb_substr(strtolower(trim($reviewerEmail)), 0, 255);
		$this->decision = in_array($decision, [self::DECISION_COMMENT, self::DECISION_APPROVED, self::DECISION_CHANGES_REQUESTED], true) ?
			$decision :
			self::DECISION_COMMENT;
		$this->comment = mb_substr(trim($comment), 0, 2000);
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

	public function getShareLinkId(): int
	{
		return $this->shareLinkId;
	}

	public function getAssetId(): int
	{
		return $this->assetId;
	}

	public function getReviewerName(): string
	{
		return $this->reviewerName;
	}

	public function getReviewerEmail(): string
	{
		return $this->reviewerEmail;
	}

	public function getDecision(): string
	{
		return $this->decision;
	}

	public function getComment(): string
	{
		return $this->comment;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'shareLinkId' => $this->shareLinkId,
			'assetId' => $this->assetId,
			'reviewerName' => $this->reviewerName,
			'reviewerEmail' => $this->reviewerEmail,
			'decision' => $this->decision,
			'comment' => $this->comment,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
