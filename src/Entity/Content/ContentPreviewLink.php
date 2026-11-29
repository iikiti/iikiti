<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Content\ContentPreviewLinkRepository;

#[ORM\Entity(repositoryClass: ContentPreviewLinkRepository::class)]
#[ORM\Table(name: 'content_preview_links')]
#[ORM\Index(name: 'idx_cpl_target', columns: ['object_id', 'revoked_at', 'expires_at'])]
#[ORM\Index(name: 'idx_cpl_site_expires', columns: ['site_id', 'expires_at'])]
class ContentPreviewLink
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'token_id', type: Types::STRING, length: 32, unique: true)]
	private string $tokenId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 64)]
	private string $objectType;

	#[ORM\Column(name: 'object_id', type: Types::BIGINT)]
	private int|string $objectId;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $mode;

	#[ORM\Column(name: 'revision_number', type: Types::INTEGER, nullable: true)]
	private ?int $revisionNumber;

	#[ORM\Column(name: 'preview_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $previewAt;

	#[ORM\Column(type: Types::STRING, length: 128, options: ['default' => ''])]
	private string $label;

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
		int|string $siteId,
		string $objectType,
		int|string $objectId,
		string $mode,
		\DateTimeImmutable $expiresAt,
		string $stateSalt,
		?int $revisionNumber = null,
		?\DateTimeImmutable $previewAt = null,
		string $label = '',
		int|string|null $createdByUserId = null,
		?int $maxViews = null,
	) {
		$this->tokenId = $tokenId;
		$this->siteId = $siteId;
		$this->objectType = strtolower(trim($objectType));
		$this->objectId = $objectId;
		$this->mode = $mode;
		$this->expiresAt = $expiresAt;
		$this->stateSalt = $stateSalt;
		$this->revisionNumber = $revisionNumber;
		$this->previewAt = $previewAt;
		$this->label = mb_substr(trim($label), 0, 128);
		$this->createdByUserId = $createdByUserId;
		$this->maxViews = $maxViews;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getTokenId(): string
	{
		return $this->tokenId;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function getObjectId(): int
	{
		return (int) $this->objectId;
	}

	public function getMode(): string
	{
		return $this->mode;
	}

	public function getRevisionNumber(): ?int
	{
		return $this->revisionNumber;
	}

	public function getPreviewAt(): ?\DateTimeImmutable
	{
		return $this->previewAt;
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function getStateSalt(): string
	{
		return $this->stateSalt;
	}

	public function getCreatedByUserId(): ?int
	{
		return null === $this->createdByUserId ? null : (int) $this->createdByUserId;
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
		$this->revokedAt = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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
