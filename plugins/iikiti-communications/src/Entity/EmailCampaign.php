<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Communications\Repository\EmailCampaignRepository;

#[ORM\Entity(repositoryClass: EmailCampaignRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('email_campaign')]
class EmailCampaign extends DbObject
{
	public const string KIND_NEWSLETTER = 'newsletter';
	public const string KIND_DRIP = 'drip';

	public const string STATUS_DRAFT = 'draft';
	public const string STATUS_SCHEDULED = 'scheduled';
	public const string STATUS_SENDING = 'sending';
	public const string STATUS_SENT = 'sent';
	public const string STATUS_CANCELLED = 'cancelled';

	#[ORM\Column(name: 'comm_campaign_kind', type: Types::STRING, length: 16, nullable: true)]
	private ?string $kind = self::KIND_NEWSLETTER;

	#[ORM\Column(name: 'comm_campaign_status', type: Types::STRING, length: 24, nullable: true)]
	private ?string $status = self::STATUS_DRAFT;

	#[ORM\Column(name: 'comm_campaign_list_id', type: Types::BIGINT, nullable: true)]
	private ?int $listId = null;

	#[ORM\Column(name: 'comm_campaign_template_id', type: Types::BIGINT, nullable: true)]
	private ?int $templateId = null;

	#[ORM\Column(name: 'comm_campaign_scheduled_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $scheduledAt = null;

	/** @var list<array{templateId: int, delayMinutes: int}>|null */
	#[ORM\Column(name: 'comm_campaign_steps', type: Types::JSON, nullable: true)]
	private ?array $steps = null;

	public function getKind(): string
	{
		return $this->kind ?? self::KIND_NEWSLETTER;
	}

	public function setKind(string $kind): static
	{
		$this->kind = $kind;

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status ?? self::STATUS_DRAFT;
	}

	public function setStatus(string $status): static
	{
		$this->status = $status;

		return $this;
	}

	public function getListId(): ?int
	{
		return $this->listId;
	}

	public function setListId(?int $listId): static
	{
		$this->listId = $listId;

		return $this;
	}

	public function getTemplateId(): ?int
	{
		return $this->templateId;
	}

	public function setTemplateId(?int $templateId): static
	{
		$this->templateId = $templateId;

		return $this;
	}

	public function getScheduledAt(): ?\DateTimeImmutable
	{
		return $this->scheduledAt;
	}

	public function setScheduledAt(?\DateTimeImmutable $scheduledAt): static
	{
		$this->scheduledAt = $scheduledAt;

		return $this;
	}

	/** @return list<array{templateId: int, delayMinutes: int}> */
	public function getSteps(): array
	{
		return $this->steps ?? [];
	}

	/** @param list<array{templateId: int, delayMinutes: int}> $steps */
	public function setSteps(array $steps): static
	{
		$this->steps = $steps;

		return $this;
	}
}
