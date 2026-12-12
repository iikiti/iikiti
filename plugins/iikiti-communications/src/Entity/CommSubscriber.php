<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_subscribers')]
#[ORM\UniqueConstraint(name: 'uniq_comm_subscribers_site_hash', columns: ['site_id', 'email_hash'])]
#[ORM\Index(name: 'idx_comm_subscribers_site_status', columns: ['site_id', 'status'])]
class CommSubscriber
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'email', type: Types::STRING, length: 320)]
	private string $email;

	#[ORM\Column(name: 'email_hash', type: Types::STRING, length: 128)]
	private string $emailHash;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = 'active';

	#[ORM\Column(name: 'locale', type: Types::STRING, length: 16, nullable: true)]
	private ?string $locale = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, string $email, string $emailHash, ?string $locale = null)
	{
		$this->siteId = $siteId;
		$this->email = $email;
		$this->emailHash = $emailHash;
		$this->locale = $locale;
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

	public function getEmail(): string
	{
		return $this->email;
	}

	public function setEmail(string $email): static
	{
		$this->email = $email;

		return $this;
	}

	public function getEmailHash(): string
	{
		return $this->emailHash;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): static
	{
		$this->status = $status;

		return $this;
	}

	public function getLocale(): ?string
	{
		return $this->locale;
	}

	public function setLocale(?string $locale): static
	{
		$this->locale = $locale;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
