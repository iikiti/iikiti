<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;

#[ORM\Entity(repositoryClass: WebPushVapidKeyRepository::class)]
#[ORM\Table(name: 'web_push_vapid_keys')]
#[ORM\Index(name: 'idx_web_push_vapid_site_status', columns: ['site_id', 'status'])]
class WebPushVapidKey
{
	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_RETIRING = 'retiring';
	public const string STATUS_RETIRED = 'retired';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'subject', type: Types::STRING, length: 255)]
	private string $subject;

	#[ORM\Column(name: 'public_key', type: Types::STRING, length: 128)]
	private string $publicKey;

	#[ORM\Column(name: 'private_key_encrypted', type: Types::TEXT)]
	private string $privateKeyEncrypted;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'rotated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $rotatedAt = null;

	public function __construct(
		int $siteId,
		string $subject,
		string $publicKey,
		string $privateKeyEncrypted,
	) {
		$this->siteId = $siteId;
		$this->subject = $subject;
		$this->publicKey = $publicKey;
		$this->privateKeyEncrypted = $privateKeyEncrypted;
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

	public function getSubject(): string
	{
		return $this->subject;
	}

	public function setSubject(string $subject): static
	{
		$this->subject = $subject;

		return $this;
	}

	public function getPublicKey(): string
	{
		return $this->publicKey;
	}

	public function getPrivateKeyEncrypted(): string
	{
		return $this->privateKeyEncrypted;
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

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getRotatedAt(): ?\DateTimeImmutable
	{
		return $this->rotatedAt;
	}

	public function setRotatedAt(?\DateTimeImmutable $rotatedAt): static
	{
		$this->rotatedAt = $rotatedAt;

		return $this;
	}
}
