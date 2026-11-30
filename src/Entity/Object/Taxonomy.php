<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\TaxonomyRepository;

/**
 * Taxonomy definition (e.g. hierarchical Categories or flat Tags), scoped per
 * site (`site_id > 0`) or global (`site_id = 0`, writable by global admins).
 */
#[ORM\Entity(repositoryClass: TaxonomyRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('taxonomy')]
class Taxonomy extends DbObject
{
	public const SITE_SPECIFIC = false;

	#[ORM\Column(name: 'taxonomy_slug', type: Types::STRING, length: 64, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'taxonomy_hierarchical', type: Types::BOOLEAN, nullable: true)]
	private ?bool $hierarchical = false;

	/** @var list<string>|null */
	#[ORM\Column(name: 'taxonomy_object_types', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $objectTypes = null;

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(?string $slug): void
	{
		$this->slug = $slug;
	}

	public function isHierarchical(): bool
	{
		return (bool) ($this->hierarchical ?? false);
	}

	public function setHierarchical(bool $hierarchical): void
	{
		$this->hierarchical = $hierarchical;
	}

	/** @return list<string> */
	public function getObjectTypes(): array
	{
		return is_array($this->objectTypes) ? array_map('strval', $this->objectTypes) : [];
	}

	/** @param list<string> $objectTypes */
	public function setObjectTypes(array $objectTypes): void
	{
		$this->objectTypes = array_values(array_unique(array_filter(array_map('strval', $objectTypes), static fn (string $s): bool => '' !== $s)));
	}

	public function getLabel(): string
	{
		$raw = $this->getProperties()->get('label')?->getValue();

		return is_string($raw) && '' !== $raw ? $raw : ($this->slug ?? '');
	}

	public function setLabel(string $label): void
	{
		$this->setProperty('label', trim($label));
	}
}
