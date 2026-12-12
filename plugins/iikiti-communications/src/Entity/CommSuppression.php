<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_suppressions')]
#[ORM\UniqueConstraint(name: 'uniq_comm_suppressions_site_hash', columns: ['site_id', 'email_hash'])]
class CommSuppression
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'email_hash', type: Types::STRING, length: 128)]
	private string $emailHash;

	#[ORM\Column(name: 'reason', type: Types::STRING, length: 32)]
	private string $reason;

	#[ORM\Column(name: 'source', type: Types::STRING, length: 32)]
	private string $source;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	public function __construct(
		int $siteId,
		string $emailHash,
		string $reason,
		string $source = 'webhook',
		?\DateTimeImmutable $expiresAt = null,
	) {
		$this->siteId = $siteId;
		$this->emailHash = $emailHash;
		$this->reason = $reason;
		$this->source = $source;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->expiresAt = $expiresAt;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getEmailHash(): string
	{
		return $this->emailHash;
	}

	public function getReason(): string
	{
		return $this->reason;
	}
}
