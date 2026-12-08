<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Forms\Repository\FormRevisionRepository;

#[ORM\Entity(repositoryClass: FormRevisionRepository::class, readOnly: true)]
#[ORM\Table(name: 'form_revisions')]
class FormRevision
{
	public const SCHEMA_VERSION = 1;
	public const MAX_NOTE_LENGTH = 1000;

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'form_id', type: Types::BIGINT)]
	private int $formId;

	#[ORM\Column(name: 'revision_number', type: Types::INTEGER)]
	private int $revisionNumber;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $kind;

	/** @var array<string,mixed> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $snapshot;

	#[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $contentHash;

	#[ORM\Column(name: 'schema_version', type: Types::SMALLINT)]
	private int $schemaVersion = self::SCHEMA_VERSION;

	#[ORM\Column(name: 'author_id', type: Types::BIGINT, nullable: true)]
	private ?int $authorId;

	#[ORM\Column(name: 'author_label', type: Types::STRING, length: 255, nullable: true)]
	private ?string $authorLabel;

	#[ORM\Column(name: 'change_note', type: Types::TEXT, nullable: true)]
	private ?string $changeNote;

	/** @var array<string,mixed>|null */
	#[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $metadata;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param array<string,mixed>      $snapshot
	 * @param array<string,mixed>|null $metadata
	 */
	public function __construct(
		int $siteId,
		int $formId,
		int $revisionNumber,
		string $kind,
		array $snapshot,
		string $contentHash,
		?int $authorId,
		?string $authorLabel,
		?string $changeNote,
		?array $metadata,
		\DateTimeImmutable $createdAt,
	) {
		$this->siteId = $siteId;
		$this->formId = $formId;
		$this->revisionNumber = $revisionNumber;
		$this->kind = $kind;
		$this->snapshot = $snapshot;
		$this->contentHash = $contentHash;
		$this->authorId = $authorId;
		$this->authorLabel = null === $authorLabel ? null : mb_substr($authorLabel, 0, 255);
		$this->changeNote = self::normalizeNote($changeNote);
		$this->metadata = $metadata;
		$this->createdAt = $createdAt;
	}

	public static function normalizeNote(?string $note): ?string
	{
		if (null === $note || '' === trim($note)) {
			return null;
		}

		return mb_substr(trim($note), 0, self::MAX_NOTE_LENGTH);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getFormId(): int
	{
		return $this->formId;
	}

	public function getRevisionNumber(): int
	{
		return $this->revisionNumber;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	/** @return array<string,mixed> */
	public function getSnapshot(): array
	{
		return $this->snapshot;
	}

	public function getContentHash(): string
	{
		return $this->contentHash;
	}

	public function getAuthorId(): ?int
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

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string,mixed> */
	public function toMetadataArray(): array
	{
		return [
			'id' => $this->id,
			'formId' => $this->formId,
			'revisionNumber' => $this->revisionNumber,
			'kind' => $this->kind,
			'contentHash' => trim($this->contentHash),
			'authorId' => $this->authorId,
			'authorLabel' => $this->authorLabel,
			'changeNote' => $this->changeNote,
			'metadata' => $this->metadata,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}

	/** @return array<string,mixed> */
	public function toFullArray(): array
	{
		return [
			...$this->toMetadataArray(),
			'snapshot' => $this->snapshot,
		];
	}
}
