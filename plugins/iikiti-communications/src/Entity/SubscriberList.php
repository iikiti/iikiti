<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Communications\Repository\SubscriberListRepository;

#[ORM\Entity(repositoryClass: SubscriberListRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('subscriber_list')]
class SubscriberList extends DbObject
{
	#[ORM\Column(name: 'comm_list_slug', type: Types::STRING, length: 120, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'comm_list_double_opt_in', type: Types::BOOLEAN, nullable: true)]
	private ?bool $doubleOptIn = true;

	#[ORM\Column(name: 'comm_list_consent_text', type: Types::TEXT, nullable: true)]
	private ?string $consentText = null;

	#[ORM\Column(name: 'comm_list_consent_version', type: Types::STRING, length: 32, nullable: true)]
	private ?string $consentVersion = '1.0';

	#[ORM\Column(name: 'comm_list_confirm_template_id', type: Types::BIGINT, nullable: true)]
	private ?int $confirmTemplateId = null;

	#[ORM\Column(name: 'comm_list_tracking_disclosed', type: Types::BOOLEAN, nullable: true)]
	private ?bool $trackingDisclosed = false;

	public function getSlug(): string
	{
		return $this->slug ?? '';
	}

	public function setSlug(string $slug): static
	{
		$this->slug = $slug;

		return $this;
	}

	public function isDoubleOptIn(): bool
	{
		return $this->doubleOptIn ?? true;
	}

	public function setDoubleOptIn(bool $doubleOptIn): static
	{
		$this->doubleOptIn = $doubleOptIn;

		return $this;
	}

	public function getConsentText(): string
	{
		return $this->consentText ?? '';
	}

	public function setConsentText(string $consentText): static
	{
		$this->consentText = $consentText;

		return $this;
	}

	public function getConsentVersion(): string
	{
		return $this->consentVersion ?? '1.0';
	}

	public function setConsentVersion(string $consentVersion): static
	{
		$this->consentVersion = $consentVersion;

		return $this;
	}

	public function getConfirmTemplateId(): ?int
	{
		return $this->confirmTemplateId;
	}

	public function setConfirmTemplateId(?int $confirmTemplateId): static
	{
		$this->confirmTemplateId = $confirmTemplateId;

		return $this;
	}

	public function isTrackingDisclosed(): bool
	{
		return $this->trackingDisclosed ?? false;
	}

	public function setTrackingDisclosed(bool $trackingDisclosed): static
	{
		$this->trackingDisclosed = $trackingDisclosed;

		return $this;
	}
}
