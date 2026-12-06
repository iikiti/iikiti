<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\NavigationMenuRepository;

/**
 * Navigation menu definition, scoped per site (`site_id > 0`) or global
 * (`site_id = 0`, writable by global admins).
 */
#[ORM\Entity(repositoryClass: NavigationMenuRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('navigationmenu')]
class NavigationMenu extends DbObject
{
	public const SITE_SPECIFIC = false;

	#[ORM\Column(name: 'menu_slug', type: Types::STRING, length: 64, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'menu_location', type: Types::STRING, length: 64, nullable: true)]
	private ?string $location = null;

	#[ORM\Column(name: 'menu_max_depth', type: Types::SMALLINT, nullable: true)]
	private ?int $maxDepth = 4;

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(?string $slug): void
	{
		$this->slug = $slug;
	}

	public function getLocation(): ?string
	{
		return $this->location;
	}

	public function setLocation(?string $location): void
	{
		$this->location = $location;
	}

	public function getMaxDepth(): int
	{
		return max(1, min(6, $this->maxDepth ?? 4));
	}

	public function setMaxDepth(?int $maxDepth): void
	{
		$this->maxDepth = null === $maxDepth ? null : max(1, min(6, $maxDepth));
	}

	public function getName(): string
	{
		$raw = $this->getProperties()->get('name')?->getValue();
		if (is_string($raw) && '' !== trim($raw)) {
			return trim($raw);
		}
		if (is_array($raw)) {
			$translations = is_array($raw['translations'] ?? null) ? $raw['translations'] : $raw;
			foreach ($translations as $value) {
				if (is_string($value) && '' !== trim($value)) {
					return trim($value);
				}
			}
		}

		return $this->slug ?? '';
	}

	/** @param string|array<string,mixed> $name */
	public function setName(string|array $name): void
	{
		$this->setProperty('name', is_string($name) ? trim($name) : $name);
	}

	public function getDescription(): string
	{
		$raw = $this->getProperties()->get('description')?->getValue();

		return is_string($raw) ? trim($raw) : '';
	}

	public function setDescription(string $description): void
	{
		$this->setProperty('description', trim($description));
	}
}
