<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_subscription_dunning_steps')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_dunning_step_sched_num', columns: ['schedule_id', 'step_number'])]
#[ORM\Index(name: 'idx_ecom_dunning_step_site', columns: ['site_id'])]
class DunningScheduleStep
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'schedule_id', type: Types::BIGINT)]
	private int $scheduleId;

	#[ORM\Column(name: 'step_number', type: Types::SMALLINT)]
	private int $stepNumber;

	#[ORM\Column(name: 'delay_hours', type: Types::INTEGER)]
	private int $delayHours;

	#[ORM\Column(name: 'email_sender_key', type: Types::STRING, length: 64, nullable: true)]
	private ?string $emailSenderKey = null;

	#[ORM\Column(name: 'subject_override', type: Types::STRING, length: 191, nullable: true)]
	private ?string $subjectOverride = null;

	#[ORM\Column(name: 'send_card_update_link', type: Types::BOOLEAN)]
	private bool $sendCardUpdateLink = true;

	public function __construct(
		int $siteId,
		int $scheduleId,
		int $stepNumber,
		int $delayHours,
		?string $emailSenderKey = null,
		?string $subjectOverride = null,
		bool $sendCardUpdateLink = true,
	) {
		$this->siteId = $siteId;
		$this->scheduleId = $scheduleId;
		$this->stepNumber = max(1, min(10, $stepNumber));
		$this->delayHours = max(1, min(2160, $delayHours));
		$this->emailSenderKey = null !== $emailSenderKey && '' !== trim($emailSenderKey) ? substr(trim($emailSenderKey), 0, 64) : null;
		$this->subjectOverride = null !== $subjectOverride && '' !== trim($subjectOverride) ? mb_substr(trim($subjectOverride), 0, 191) : null;
		$this->sendCardUpdateLink = $sendCardUpdateLink;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getScheduleId(): int
	{
		return $this->scheduleId;
	}

	public function getStepNumber(): int
	{
		return $this->stepNumber;
	}

	public function getDelayHours(): int
	{
		return $this->delayHours;
	}

	public function getEmailSenderKey(): ?string
	{
		return $this->emailSenderKey;
	}

	public function getSubjectOverride(): ?string
	{
		return $this->subjectOverride;
	}

	public function shouldSendCardUpdateLink(): bool
	{
		return $this->sendCardUpdateLink;
	}
}
