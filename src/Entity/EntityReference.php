<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\EntityReferenceRepository;

/**
 * Derived inverted dependency edge mapping a source entity (DbObject or
 * standalone plugin/core entity) to a referenced target entity or path.
 * Fully rebuildable via `iikiti:references:rebuild`.
 */
#[ORM\Entity(repositoryClass: EntityReferenceRepository::class)]
#[ORM\Table(name: 'entity_references')]
#[ORM\UniqueConstraint(name: 'uq_entity_references_edge_hash', columns: ['edge_hash'])]
#[ORM\Index(name: 'idx_entity_references_target', columns: ['target_type', 'target_id', 'site_id', 'is_draft'])]
#[ORM\Index(name: 'idx_entity_references_source', columns: ['source_type', 'source_id', 'contributor_key'])]
class EntityReference
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int|string $siteId = 0;

	#[ORM\Column(name: 'source_type', type: Types::STRING, length: 64)]
	private string $sourceType;

	#[ORM\Column(name: 'source_id', type: Types::STRING, length: 128)]
	private string $sourceId;

	#[ORM\Column(name: 'source_site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int|string $sourceSiteId = 0;

	#[ORM\Column(name: 'target_type', type: Types::STRING, length: 64)]
	private string $targetType;

	#[ORM\Column(name: 'target_id', type: Types::STRING, length: 128)]
	private string $targetId;

	#[ORM\Column(name: 'target_key', type: Types::STRING, length: 512, nullable: true)]
	private ?string $targetKey = null;

	#[ORM\Column(name: 'relation_type', type: Types::STRING, length: 48)]
	private string $relationType;

	#[ORM\Column(name: 'field_path', type: Types::STRING, length: 255, options: ['default' => ''])]
	private string $fieldPath = '';

	#[ORM\Column(name: 'is_draft', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $isDraft = false;

	#[ORM\Column(name: 'is_broken', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $isBroken = false;

	#[ORM\Column(name: 'broken_reason', type: Types::STRING, length: 64, nullable: true)]
	private ?string $brokenReason = null;

	#[ORM\Column(name: 'contributor_key', type: Types::STRING, length: 64)]
	private string $contributorKey;

	#[ORM\Column(name: 'edge_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $edgeHash;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int|string $siteId,
		string $sourceType,
		string $sourceId,
		int|string $sourceSiteId,
		string $targetType,
		string $targetId,
		string $relationType,
		string $contributorKey,
		string $fieldPath = '',
		bool $isDraft = false,
		bool $isBroken = false,
		?string $brokenReason = null,
		?string $targetKey = null,
		?\DateTimeImmutable $updatedAt = null,
	) {
		$this->siteId = (int) $siteId;
		$this->sourceType = $sourceType;
		$this->sourceId = $sourceId;
		$this->sourceSiteId = (int) $sourceSiteId;
		$this->targetType = $targetType;
		$this->targetId = $targetId;
		$this->targetKey = $targetKey;
		$this->relationType = $relationType;
		$this->contributorKey = $contributorKey;
		$this->fieldPath = mb_substr($fieldPath, 0, 255);
		$this->isDraft = $isDraft;
		$this->isBroken = $isBroken;
		$this->brokenReason = $brokenReason;
		$this->edgeHash = self::computeEdgeHash(
			$this->siteId,
			$sourceType,
			$sourceId,
			$contributorKey,
			$targetType,
			$targetId,
			$relationType,
			$this->fieldPath,
			$isDraft,
		);
		$this->updatedAt = $updatedAt ?? new \DateTimeImmutable();
	}

	public static function computeEdgeHash(
		int $siteId,
		string $sourceType,
		string $sourceId,
		string $contributorKey,
		string $targetType,
		string $targetId,
		string $relationType,
		string $fieldPath,
		bool $isDraft,
	): string {
		$payload = implode("\0", [
			(string) $siteId,
			$sourceType,
			$sourceId,
			$contributorKey,
			$targetType,
			$targetId,
			$relationType,
			mb_substr($fieldPath, 0, 255),
			$isDraft ? '1' : '0',
		]);

		return hash('sha256', $payload);
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getSourceType(): string
	{
		return $this->sourceType;
	}

	public function getSourceId(): string
	{
		return $this->sourceId;
	}

	public function getSourceSiteId(): int
	{
		return (int) $this->sourceSiteId;
	}

	public function getTargetType(): string
	{
		return $this->targetType;
	}

	public function getTargetId(): string
	{
		return $this->targetId;
	}

	public function getTargetKey(): ?string
	{
		return $this->targetKey;
	}

	public function getRelationType(): string
	{
		return $this->relationType;
	}

	public function getFieldPath(): string
	{
		return $this->fieldPath;
	}

	public function isDraft(): bool
	{
		return $this->isDraft;
	}

	public function isBroken(): bool
	{
		return $this->isBroken;
	}

	public function getBrokenReason(): ?string
	{
		return $this->brokenReason;
	}

	public function getContributorKey(): string
	{
		return $this->contributorKey;
	}

	public function getEdgeHash(): string
	{
		return $this->edgeHash;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
