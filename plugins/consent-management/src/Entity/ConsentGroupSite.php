<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'consent_group_sites')]
#[ORM\UniqueConstraint(name: 'uniq_consent_group_sites_site_id', columns: ['site_id'])]
#[ORM\Index(name: 'idx_consent_group_sites_group_id', columns: ['consent_group_id'])]
class ConsentGroupSite
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'consent_group_id', type: Types::BIGINT)]
	private int $consentGroupId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $consentGroupId, int $siteId)
	{
		$this->consentGroupId = $consentGroupId;
		$this->siteId = $siteId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getConsentGroupId(): int
	{
		return $this->consentGroupId;
	}

	public function setConsentGroupId(int $consentGroupId): void
	{
		$this->consentGroupId = $consentGroupId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
