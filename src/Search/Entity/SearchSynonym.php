<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Search\Enum\SearchSynonymType;
use iikiti\CMS\Search\Repository\SearchSynonymRepository;

/**
 * Query-time synonym or typo override entry scoped per site (or global site_id = 0)
 * and optionally restricted to a specific non-admin search index slug.
 */
#[ORM\Entity(repositoryClass: SearchSynonymRepository::class)]
#[ORM\Table(name: 'search_synonyms')]
#[ORM\Index(name: 'idx_search_synonyms_site_enabled', columns: ['site_id', 'enabled', 'index_slug'])]
class SearchSynonym
{
	public const MAX_TERMS = 20;
	public const MAX_TERM_LENGTH = 100;
	public const MAX_SOURCE_TERM_LENGTH = 128;

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string $siteId;

	#[ORM\Column(name: 'index_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $indexSlug;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $type;

	#[ORM\Column(name: 'source_term', type: Types::STRING, length: 128, nullable: true)]
	private ?string $sourceTerm;

	/** @var list<string> */
	#[ORM\Column(type: Types::JSON)]
	private array $terms;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $enabled = true;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<string> $terms
	 */
	public function __construct(
		int|string $siteId,
		SearchSynonymType $type,
		array $terms,
		?string $sourceTerm = null,
		?string $indexSlug = null,
		bool $enabled = true,
		?string $notes = null,
	) {
		$this->siteId = $siteId;
		$this->type = $type->value;
		$this->terms = $terms;
		$this->sourceTerm = $sourceTerm;
		$this->indexSlug = $indexSlug;
		$this->enabled = $enabled;
		$this->notes = $notes;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->updatedAt = $this->createdAt;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function setSiteId(int|string $siteId): static
	{
		$this->siteId = $siteId;
		$this->touch();

		return $this;
	}

	public function getIndexSlug(): ?string
	{
		return $this->indexSlug;
	}

	public function setIndexSlug(?string $indexSlug): static
	{
		$this->indexSlug = null !== $indexSlug && '' !== trim($indexSlug) ? strtolower(trim($indexSlug)) : null;
		$this->touch();

		return $this;
	}

	public function getType(): SearchSynonymType
	{
		return SearchSynonymType::from($this->type);
	}

	public function setType(SearchSynonymType $type): static
	{
		$this->type = $type->value;
		$this->touch();

		return $this;
	}

	public function getSourceTerm(): ?string
	{
		return $this->sourceTerm;
	}

	public function setSourceTerm(?string $sourceTerm): static
	{
		$this->sourceTerm = $sourceTerm;
		$this->touch();

		return $this;
	}

	/**
	 * @return list<string>
	 */
	public function getTerms(): array
	{
		return $this->terms;
	}

	/**
	 * @param list<string> $terms
	 */
	public function setTerms(array $terms): static
	{
		$this->terms = $terms;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): static
	{
		$this->enabled = $enabled;
		$this->touch();

		return $this;
	}

	public function getNotes(): ?string
	{
		return $this->notes;
	}

	public function setNotes(?string $notes): static
	{
		$this->notes = $notes;
		$this->touch();

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
