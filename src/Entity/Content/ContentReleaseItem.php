<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;

/**
 * Staged item belonging to a {@see \iikiti\CMS\Entity\Object\ContentRelease}.
 *
 * Stored in a standalone table to enforce exclusive active-release membership
 * via a PostgreSQL partial unique index on (site_id, adapter_key, target_type, target_id)
 * WHERE is_active = true AND target_id IS NOT NULL.
 */
#[ORM\Entity(repositoryClass: ContentReleaseItemRepository::class)]
#[ORM\Table(name: 'content_release_items')]
#[ORM\Index(name: 'idx_cri_release_order', columns: ['release_id', 'sort_order', 'id'])]
#[ORM\Index(name: 'idx_cri_site_active_adapter', columns: ['site_id', 'is_active', 'adapter_key'])]
class ContentReleaseItem
{
	public const OP_PUBLISH = 'publish';
	public const OP_UNPUBLISH = 'unpublish';
	public const OP_CREATE = 'create';
	public const OP_UPDATE = 'update';
	public const OP_ENABLE = 'enable';
	public const OP_DISABLE = 'disable';
	public const OP_DELETE = 'delete';

	/** @var list<string> */
	public const VALID_OPERATIONS = [
		self::OP_PUBLISH,
		self::OP_UNPUBLISH,
		self::OP_CREATE,
		self::OP_UPDATE,
		self::OP_ENABLE,
		self::OP_DISABLE,
		self::OP_DELETE,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'release_id', type: Types::BIGINT)]
	private int|string $releaseId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'adapter_key', type: Types::STRING, length: 64)]
	private string $adapterKey;

	#[ORM\Column(name: 'target_type', type: Types::STRING, length: 64)]
	private string $targetType;

	#[ORM\Column(name: 'target_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $targetId = null;

	#[ORM\Column(name: 'operation', type: Types::STRING, length: 32)]
	private string $operation;

	#[ORM\Column(name: 'pinned_revision_number', type: Types::INTEGER, nullable: true)]
	private ?int $pinnedRevisionNumber = null;

	#[ORM\Column(name: 'baseline_revision_number', type: Types::INTEGER, nullable: true)]
	private ?int $baselineRevisionNumber = null;

	#[ORM\Column(name: 'baseline_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $baselineHash = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'staged_payload', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $stagedPayload = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'rollback_snapshot', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $rollbackSnapshot = null;

	#[ORM\Column(name: 'is_active', type: Types::BOOLEAN, options: ['default' => true])]
	private bool $isActive = true;

	#[ORM\Column(name: 'sort_order', type: Types::INTEGER, options: ['default' => 100])]
	private int $sortOrder = 100;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string, mixed>|null $stagedPayload
	 */
	public function __construct(
		int|string $releaseId,
		int|string $siteId,
		string $adapterKey,
		string $targetType,
		?int $targetId,
		string $operation,
		?array $stagedPayload = null,
		int $sortOrder = 100,
	) {
		if (!in_array($operation, self::VALID_OPERATIONS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid release item operation "%s".', $operation));
		}
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->releaseId = $releaseId;
		$this->siteId = $siteId;
		$this->adapterKey = strtolower(trim($adapterKey));
		$this->targetType = strtolower(trim($targetType));
		$this->targetId = $targetId;
		$this->operation = $operation;
		$this->stagedPayload = $stagedPayload;
		$this->sortOrder = $sortOrder;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getReleaseId(): int
	{
		return (int) $this->releaseId;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getAdapterKey(): string
	{
		return $this->adapterKey;
	}

	public function getTargetType(): string
	{
		return $this->targetType;
	}

	public function getTargetId(): ?int
	{
		return null !== $this->targetId ? (int) $this->targetId : null;
	}

	public function setTargetId(?int $targetId): void
	{
		$this->targetId = $targetId;
		$this->touch();
	}

	public function getOperation(): string
	{
		return $this->operation;
	}

	public function setOperation(string $operation): void
	{
		if (!in_array($operation, self::VALID_OPERATIONS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid release item operation "%s".', $operation));
		}
		$this->operation = $operation;
		$this->touch();
	}

	public function getPinnedRevisionNumber(): ?int
	{
		return $this->pinnedRevisionNumber;
	}

	public function setPinnedRevisionNumber(?int $pinnedRevisionNumber): void
	{
		$this->pinnedRevisionNumber = $pinnedRevisionNumber;
		$this->touch();
	}

	public function getBaselineRevisionNumber(): ?int
	{
		return $this->baselineRevisionNumber;
	}

	public function setBaselineRevisionNumber(?int $baselineRevisionNumber): void
	{
		$this->baselineRevisionNumber = $baselineRevisionNumber;
		$this->touch();
	}

	public function getBaselineHash(): ?string
	{
		return $this->baselineHash;
	}

	public function setBaselineHash(?string $baselineHash): void
	{
		$this->baselineHash = $baselineHash;
		$this->touch();
	}

	/** @return array<string, mixed>|null */
	public function getStagedPayload(): ?array
	{
		return $this->stagedPayload;
	}

	/** @param array<string, mixed>|null $stagedPayload */
	public function setStagedPayload(?array $stagedPayload): void
	{
		$this->stagedPayload = $stagedPayload;
		$this->touch();
	}

	/** @return array<string, mixed>|null */
	public function getRollbackSnapshot(): ?array
	{
		return $this->rollbackSnapshot;
	}

	/** @param array<string, mixed>|null $rollbackSnapshot */
	public function setRollbackSnapshot(?array $rollbackSnapshot): void
	{
		$this->rollbackSnapshot = $rollbackSnapshot;
		$this->touch();
	}

	public function isActive(): bool
	{
		return $this->isActive;
	}

	public function setIsActive(bool $isActive): void
	{
		$this->isActive = $isActive;
		$this->touch();
	}

	public function getSortOrder(): int
	{
		return $this->sortOrder;
	}

	public function setSortOrder(int $sortOrder): void
	{
		$this->sortOrder = $sortOrder;
		$this->touch();
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
