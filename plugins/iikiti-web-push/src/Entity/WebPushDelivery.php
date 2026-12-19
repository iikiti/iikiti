<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'web_push_deliveries')]
#[ORM\UniqueConstraint(name: 'uq_web_push_deliveries_campaign_sub', columns: ['campaign_id', 'subscription_id'])]
#[ORM\Index(name: 'idx_web_push_deliveries_campaign_status', columns: ['campaign_id', 'status'])]
#[ORM\Index(name: 'idx_web_push_deliveries_site_created', columns: ['site_id', 'created_at'])]
class WebPushDelivery
{
	public const string STATUS_PENDING = 'pending';
	public const string STATUS_SENDING = 'sending';
	public const string STATUS_RETRYING = 'retrying';
	public const string STATUS_SENT = 'sent';
	public const string STATUS_FAILED = 'failed';
	public const string STATUS_GONE = 'gone';
	public const string STATUS_RATE_LIMITED = 'rate_limited';
	public const string STATUS_SKIPPED_CONSENT = 'skipped_consent';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'campaign_id', type: Types::BIGINT)]
	private int $campaignId;

	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'attempt_count', type: Types::SMALLINT)]
	private int $attemptCount = 0;

	#[ORM\Column(name: 'http_status', type: Types::SMALLINT, nullable: true)]
	private ?int $httpStatus = null;

	#[ORM\Column(name: 'error_excerpt', type: Types::STRING, length: 255, nullable: true)]
	private ?string $errorExcerpt = null;

	#[ORM\Column(name: 'click_token_hash', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $clickTokenHash = null;

	#[ORM\Column(name: 'clicked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $clickedAt = null;

	#[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $sentAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, int $campaignId, int $subscriptionId)
	{
		$this->siteId = $siteId;
		$this->campaignId = $campaignId;
		$this->subscriptionId = $subscriptionId;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getSubscriptionId(): int
	{
		return $this->subscriptionId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getAttemptCount(): int
	{
		return $this->attemptCount;
	}

	public function getHttpStatus(): ?int
	{
		return $this->httpStatus;
	}

	public function getErrorExcerpt(): ?string
	{
		return $this->errorExcerpt;
	}

	public function getClickTokenHash(): ?string
	{
		return $this->clickTokenHash;
	}

	public function getClickedAt(): ?\DateTimeImmutable
	{
		return $this->clickedAt;
	}

	public function getSentAt(): ?\DateTimeImmutable
	{
		return $this->sentAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
