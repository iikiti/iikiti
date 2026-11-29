<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\TaxonomyTermRepository;

/**
 * Individual term within a {@see Taxonomy} (supporting optional hierarchy via
 * `term_parent_id` and materialized `term_path`).
 */
#[ORM\Entity(repositoryClass: TaxonomyTermRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('taxonomyterm')]
class TaxonomyTerm extends DbObject
{
	public const SITE_SPECIFIC = false;

	#[ORM\Column(name: 'term_taxonomy_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $taxonomyId = null;

	#[ORM\Column(name: 'term_parent_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $parentId = null;

	#[ORM\Column(name: 'term_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'term_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $termPath = null;

	#[ORM\Column(name: 'term_position', type: Types::INTEGER, nullable: true)]
	private ?int $position = 0;

	public function getTaxonomyId(): int
	{
		return (int) ($this->taxonomyId ?? 0);
	}

	public function setTaxonomyId(int $taxonomyId): void
	{
		$this->taxonomyId = $taxonomyId;
	}

	public function getParentId(): ?int
	{
		return null !== $this->parentId ? (int) $this->parentId : null;
	}

	public function setParentId(?int $parentId): void
	{
		$this->parentId = $parentId;
	}

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(?string $slug): void
	{
		$this->slug = $slug;
	}

	public function getTermPath(): ?string
	{
		return $this->termPath;
	}

	public function setTermPath(?string $termPath): void
	{
		$this->termPath = $termPath;
	}

	public function getPosition(): int
	{
		return $this->position ?? 0;
	}

	public function setPosition(int $position): void
	{
		$this->position = $position;
	}

	public function getName(): string
	{
		$raw = $this->getProperties()->get('name')?->getValue();

		return is_string($raw) && '' !== $raw ? $raw : ($this->slug ?? '');
	}

	public function setName(string $name): void
	{
		$this->setProperty('name', trim($name));
	}
}
