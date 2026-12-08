<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Content\ContentReleasePreviewLinkRepository;

/**
 * Revocable, short-TTL HMAC site-wide preview link for a
 * {@see \iikiti\CMS\Entity\Object\ContentRelease}.
 */
#[ORM\Entity(repositoryClass: ContentReleasePreviewLinkRepository::class)]
#[ORM\Table(name: 'content_release_preview_links')]
#[ORM\Index(name: 'idx_crpl_release', columns: ['release_id', 'revoked_at', 'expires_at'])]
#[ORM\Index(name: 'idx_crpl_site_expires', columns: ['site_id', 'expires_at'])]
class ContentReleasePreviewLink
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'token_id', type: Types::STRING, length: 32, unique: true)]
	private string $tokenId;

	#[ORM\Column(name: 'release_id', type: Types::BIGINT)]
	private int|string $releaseId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 128, options: ['default' => ''])]
	private string $label;

	#[ORM\Column(name: 'entry_path', type: Types::STRING, length: 512, options: ['default' => '/'])]
	private string $entryPath;

	#[ORM\Column(name: 'state_salt', type: Types::STRING, length: 32, options: ['fixed' => true])]
	private string $stateSalt;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $createdByUserId;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'revoked_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $revokedByUserId = null;

	#[ORM\Column(name: 'max_views', type: Types::INTEGER, nullable: true)]
	private ?int $maxViews;

	#[ORM\Column(name: 'access_count', type: Types::INTEGER, options: ['default' => 0])]
	private int $accessCount = 0;

	#[ORM\Column(name: 'last_accessed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastAccessedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		string $tokenId,
		int|string $releaseId,
		int|string $siteId,
		\DateTimeImmutable $expiresAt,
		string $stateSalt,
		string $label = '',
		string $entryPath = '/',
		int|string|null $createdByUserId = null,
		?int $maxViews = null,
	) {
		$this->tokenId = $tokenId;
		$this->releaseId = $releaseId;
		$this->siteId = $siteId;
		$this->expiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
		$this->stateSalt = $stateSalt;
		$this->label = mb_substr(trim($label), 0, 128);
		$this->entryPath = '' !== trim($entryPath) ? mb_substr(trim($entryPath), 0, 512) : '/';
		$this->createdByUserId = $createdByUserId;
		$this->maxViews = $maxViews;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getTokenId(): string
	{
		return $this->tokenId;
	}

	public function getReleaseId(): int
	{
		return (int) $this->releaseId;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function getEntryPath(): string
	{
		return $this->entryPath;
	}

	public function getStateSalt(): string
	{
		return $this->stateSalt;
	}

	public function getCreatedByUserId(): ?int
	{
		return null !== $this->createdByUserId ? (int) $this->createdByUserId : null;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function revoke(int|string|null $userId, ?\DateTimeImmutable $at = null): void
	{
		if (null !== $this->revokedAt) {
			return;
		}
		$this->revokedAt = ($at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$this->revokedByUserId = $userId;
	}

	public function isRevoked(): bool
	{
		return null !== $this->revokedAt;
	}

	public function getMaxViews(): ?int
	{
		return $this->maxViews;
	}

	public function getAccessCount(): int
	{
		return $this->accessCount;
	}

	public function getLastAccessedAt(): ?\DateTimeImmutable
	{
		return $this->lastAccessedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
