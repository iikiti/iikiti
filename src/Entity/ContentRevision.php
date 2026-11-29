<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Doctrine\SitePartitionedInterface;
use iikiti\CMS\Repository\ContentRevisionRepository;

/**
 * One immutable snapshot (blocks + settings) of an editable content target.
 *
 * Standalone, read-only entity over the site/quarter partitioned
 * `content_revisions` table; see docs/database-objects.md. The physical primary
 * key is (site_id, created_date, id); Doctrine addresses rows by `id`, like
 * the partitioned `objects` table. Database triggers keep rows append-only:
 * the only permitted changes are author redaction and following the target to
 * a new site.
 */
#[ORM\Entity(repositoryClass: ContentRevisionRepository::class, readOnly: true)]
#[ORM\Table(name: 'content_revisions')]
class ContentRevision implements SitePartitionedInterface
{
	public const SCHEMA_VERSION = 1;
	public const MAX_NOTE_LENGTH = 1000;

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'created_date', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdDate;

	#[ORM\Column(name: 'target_type', type: Types::STRING, length: 64)]
	private string $targetType;

	#[ORM\Column(name: 'target_id', type: Types::BIGINT)]
	private int|string $targetId;

	#[ORM\Column(name: 'revision_number', type: Types::INTEGER)]
	private int $revisionNumber;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $kind;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $state;

	/** @var array<string,mixed>|null */
	#[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $blocks;

	/** @var array<string,mixed> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $settings;

	#[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $contentHash;

	#[ORM\Column(name: 'schema_version', type: Types::SMALLINT)]
	private int $schemaVersion = self::SCHEMA_VERSION;

	#[ORM\Column(name: 'author_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $authorId;

	#[ORM\Column(name: 'author_label', type: Types::STRING, length: 255, nullable: true)]
	private ?string $authorLabel;

	#[ORM\Column(name: 'change_note', type: Types::TEXT, nullable: true)]
	private ?string $changeNote;

	/** @var array<string,mixed>|null */
	#[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $metadata;

	/**
	 * @param array<string,mixed>|null $metadata
	 */
	public function __construct(
		int|string $siteId,
		string $targetType,
		int|string $targetId,
		int $revisionNumber,
		RevisionKind $kind,
		RevisionState $state,
		RevisionSnapshot $snapshot,
		int|string|null $authorId,
		?string $authorLabel,
		?string $changeNote,
		?array $metadata,
		\DateTimeImmutable $createdDate,
	) {
		$this->siteId = $siteId;
		$this->targetType = $targetType;
		$this->targetId = $targetId;
		$this->revisionNumber = $revisionNumber;
		$this->kind = $kind->value;
		$this->state = $state->value;
		$this->blocks = $snapshot->blocks;
		$this->settings = $snapshot->settings;
		$this->contentHash = $snapshot->hash();
		$this->authorId = $authorId;
		$this->authorLabel = null === $authorLabel ? null : mb_substr($authorLabel, 0, 255);
		$this->changeNote = self::normalizeNote($changeNote);
		$this->metadata = $metadata;
		$this->createdDate = $createdDate;
	}

	public static function normalizeNote(?string $note): ?string
	{
		if (null === $note || '' === trim($note)) {
			return null;
		}

		return mb_substr(trim($note), 0, self::MAX_NOTE_LENGTH);
	}

	#[\Override]
	public function partitionRoot(): string
	{
		return 'content_revisions';
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	#[\Override]
	public function getSiteId(): int|string
	{
		return $this->siteId;
	}

	#[\Override]
	public function getCreatedDate(): \DateTimeImmutable
	{
		return $this->createdDate;
	}

	public function getTargetType(): string
	{
		return $this->targetType;
	}

	public function getTargetId(): int|string
	{
		return $this->targetId;
	}

	public function getRevisionNumber(): int
	{
		return $this->revisionNumber;
	}

	public function getKind(): RevisionKind
	{
		return RevisionKind::from($this->kind);
	}

	public function getState(): RevisionState
	{
		return RevisionState::from($this->state);
	}

	public function getSnapshot(): RevisionSnapshot
	{
		return new RevisionSnapshot($this->blocks, $this->settings);
	}

	public function getContentHash(): string
	{
		return $this->contentHash;
	}

	public function getSchemaVersion(): int
	{
		return $this->schemaVersion;
	}

	public function getAuthorId(): int|string|null
	{
		return $this->authorId;
	}

	public function getAuthorLabel(): ?string
	{
		return $this->authorLabel;
	}

	public function getChangeNote(): ?string
	{
		return $this->changeNote;
	}

	/** @return array<string,mixed>|null */
	public function getMetadata(): ?array
	{
		return $this->metadata;
	}
}
