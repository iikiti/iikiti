<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_consent_allowlist')]
#[ORM\Index(name: 'idx_ch_consent_allowlist_site_type', columns: ['site_id', 'entry_type'])]
class ContentHealthConsentAllowlist
{
	public const TYPE_COOKIE = 'cookie';
	public const TYPE_STORAGE_KEY = 'storage_key';
	public const TYPE_ORIGIN = 'origin';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'entry_type', type: Types::STRING, length: 24)]
	private string $entryType;

	#[ORM\Column(name: 'pattern', type: Types::STRING, length: 255)]
	private string $pattern;

	#[ORM\Column(name: 'reason', type: Types::TEXT)]
	private string $reason;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $createdByUserId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		string $entryType,
		string $pattern,
		string $reason,
		?\DateTimeImmutable $expiresAt = null,
		?int $createdByUserId = null,
	) {
		$this->siteId = $siteId;
		$this->entryType = $entryType;
		$this->pattern = mb_substr(trim($pattern), 0, 255);
		$this->reason = trim($reason);
		$this->expiresAt = $expiresAt;
		$this->createdByUserId = $createdByUserId;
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

	public function getEntryType(): string
	{
		return $this->entryType;
	}

	public function getPattern(): string
	{
		return $this->pattern;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function isExpired(?\DateTimeImmutable $now = null): bool
	{
		if (null === $this->expiresAt) {
			return false;
		}

		return $this->expiresAt <= ($now ?? new \DateTimeImmutable());
	}

	public function getCreatedByUserId(): ?int
	{
		return $this->createdByUserId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'entryType' => $this->entryType,
			'pattern' => $this->pattern,
			'reason' => $this->reason,
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'createdByUserId' => $this->createdByUserId,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
