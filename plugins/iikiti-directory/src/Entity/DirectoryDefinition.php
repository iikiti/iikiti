<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Directory\Repository\DirectoryDefinitionRepository;

#[ORM\Entity(repositoryClass: DirectoryDefinitionRepository::class)]
#[ORM\Table(name: 'directory_definitions')]
#[ORM\UniqueConstraint(name: 'uniq_directory_definitions_site_slug', columns: ['site_id', 'slug'])]
class DirectoryDefinition
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 200)]
	private string $title;

	#[ORM\Column(name: 'content_type_slug', type: Types::STRING, length: 64)]
	private string $contentTypeSlug;

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'facets_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $facetsConfig = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'sort_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $sortConfig = ['default' => 'newest', 'options' => []];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'display_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $displayConfig = ['pageSize' => 20, 'columns' => []];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'map_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $mapConfig = ['providerKey' => 'osm_leaflet', 'defaultZoom' => 10];

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $slug, string $title, string $contentTypeSlug)
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->slug = strtolower(trim($slug));
		$this->title = mb_substr(trim($title), 0, 200);
		$this->contentTypeSlug = strtolower(trim($contentTypeSlug));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): self
	{
		$this->slug = strtolower(trim($slug));
		$this->touch();

		return $this;
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function setTitle(string $title): self
	{
		$this->title = mb_substr(trim($title), 0, 200);
		$this->touch();

		return $this;
	}

	public function getContentTypeSlug(): string
	{
		return $this->contentTypeSlug;
	}

	public function setContentTypeSlug(string $contentTypeSlug): self
	{
		$this->contentTypeSlug = strtolower(trim($contentTypeSlug));
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getFacetsConfig(): array
	{
		return $this->facetsConfig;
	}

	/** @param array<string,mixed> $facetsConfig */
	public function setFacetsConfig(array $facetsConfig): self
	{
		$this->facetsConfig = $facetsConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getSortConfig(): array
	{
		return $this->sortConfig;
	}

	/** @param array<string,mixed> $sortConfig */
	public function setSortConfig(array $sortConfig): self
	{
		$this->sortConfig = $sortConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getDisplayConfig(): array
	{
		return $this->displayConfig;
	}

	/** @param array<string,mixed> $displayConfig */
	public function setDisplayConfig(array $displayConfig): self
	{
		$this->displayConfig = $displayConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getMapConfig(): array
	{
		return $this->mapConfig;
	}

	/** @param array<string,mixed> $mapConfig */
	public function setMapConfig(array $mapConfig): self
	{
		$this->mapConfig = $mapConfig;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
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

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'slug' => $this->slug,
			'title' => $this->title,
			'contentTypeSlug' => $this->contentTypeSlug,
			'facetsConfig' => $this->facetsConfig,
			'sortConfig' => $this->sortConfig,
			'displayConfig' => $this->displayConfig,
			'mapConfig' => $this->mapConfig,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
