<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;

/**
 * A reusable block entry: either a Synced Component (edit once, update
 * everywhere via `synced_component` block references) or a Starter Pattern
 * (detached copy inserted into a canvas).
 *
 * Stored as an `objects` STI row (discriminator `reusableblock`), site-scoped
 * (`site_id > 0`) or globally shared (`site_id = 0`, writable only by global
 * administrators).
 */
#[ORM\Entity(repositoryClass: ReusableBlockRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('reusableblock')]
#[PublishableObject(supportsUnpublish: true, publishOnCreate: false)]
class ReusableBlock extends DbObject
{
	public const SITE_SPECIFIC = false;

	public const KIND_SYNCED = 'synced';
	public const KIND_PATTERN = 'pattern';

	/** @var list<string> */
	public const KINDS = [self::KIND_SYNCED, self::KIND_PATTERN];

	#[ORM\Column(name: 'reusable_kind', type: Types::STRING, length: 16, nullable: true)]
	private ?string $kind = self::KIND_SYNCED;

	#[ORM\Column(name: 'reusable_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'reusable_category', type: Types::STRING, length: 64, nullable: true)]
	private ?string $category = null;

	#[ORM\Column(name: 'reusable_root_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $rootType = null;

	public function getKind(): string
	{
		return $this->kind ?? self::KIND_SYNCED;
	}

	public function setKind(string $kind): void
	{
		$normalized = strtolower(trim($kind));
		if (!in_array($normalized, self::KINDS, true)) {
			throw new \InvalidArgumentException(sprintf('Unknown reusable block kind "%s".', $kind));
		}
		$this->kind = $normalized;
	}

	public function isSynced(): bool
	{
		return self::KIND_SYNCED === $this->getKind();
	}

	public function isPattern(): bool
	{
		return self::KIND_PATTERN === $this->getKind();
	}

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(?string $slug): void
	{
		$trimmed = null === $slug ? null : trim($slug);
		$this->slug = '' === $trimmed ? null : $trimmed;
	}

	public function getCategory(): ?string
	{
		return $this->category;
	}

	public function setCategory(?string $category): void
	{
		$trimmed = null === $category ? null : trim($category);
		$this->category = '' === $trimmed ? null : $trimmed;
	}

	public function getRootType(): ?string
	{
		return $this->rootType;
	}

	public function setRootType(?string $rootType): void
	{
		$trimmed = null === $rootType ? null : trim($rootType);
		$this->rootType = '' === $trimmed ? null : $trimmed;
	}

	public function getTitle(): string
	{
		$value = $this->getProperties()->get('title')?->getValue();

		return is_string($value) ? $value : '';
	}

	public function setTitle(mixed $title): void
	{
		$this->setProperty('title', $title);
	}

	public function getDescription(): mixed
	{
		return $this->getProperties()->get('description')?->getValue();
	}

	public function setDescription(mixed $description): void
	{
		$this->setProperty('description', $description);
	}

	/**
	 * Published block tree (`{ main: [rootContainer, ...] }`).
	 *
	 * @return array<string,list<array<string,mixed>>>|null
	 */
	public function getBlocks(): ?array
	{
		$value = $this->getProperties()->get('blocks')?->getValue();

		return is_array($value) ? $value : null;
	}

	/**
	 * @param array<string,list<array<string,mixed>>> $tree
	 */
	public function setBlocks(array $tree): void
	{
		$this->setProperty('blocks', $tree);
	}

	/**
	 * Draft block tree (`{ main: [rootContainer, ...] }`).
	 *
	 * @return array<string,list<array<string,mixed>>>|null
	 */
	public function getBlocksDraft(): ?array
	{
		$value = $this->getProperties()->get('blocks_draft')?->getValue();

		return is_array($value) ? $value : null;
	}

	/**
	 * @param array<string,list<array<string,mixed>>> $tree
	 */
	public function setBlocksDraft(array $tree): void
	{
		$this->setProperty('blocks_draft', $tree);
	}

	public function getDraftVersion(): int
	{
		$value = $this->getProperties()->get('draft_version')?->getValue();

		return is_numeric($value) ? (int) $value : 0;
	}

	public function setDraftVersion(int $version): void
	{
		$this->setProperty('draft_version', $version);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getSettings(): array
	{
		$value = $this->getProperties()->get('settings')?->getValue();

		return is_array($value) ? $value : [];
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	public function setSettings(array $settings): void
	{
		$this->setProperty('settings', $settings);
	}
}
