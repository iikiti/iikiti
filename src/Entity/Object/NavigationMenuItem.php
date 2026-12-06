<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\NavigationMenuItemRepository;
use iikiti\CMS\Web\Navigation\NavigationMenuItemType;

/**
 * Individual item within a {@see NavigationMenu}, supporting hierarchical
 * nesting via `menu_item_parent_id` and explicit or dynamic link targets.
 */
#[ORM\Entity(repositoryClass: NavigationMenuItemRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('navigationmenuitem')]
class NavigationMenuItem extends DbObject
{
	public const SITE_SPECIFIC = false;

	#[ORM\Column(name: 'menu_item_menu_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $menuId = null;

	#[ORM\Column(name: 'menu_item_parent_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $parentId = null;

	#[ORM\Column(name: 'menu_item_position', type: Types::INTEGER, nullable: true)]
	private ?int $position = 0;

	#[ORM\Column(name: 'menu_item_type', type: Types::STRING, length: 32, nullable: true)]
	private ?string $itemType = NavigationMenuItemType::CUSTOM_URL->value;

	#[ORM\Column(name: 'menu_item_target_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $targetId = null;

	#[ORM\Column(name: 'menu_item_target_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $targetType = null;

	#[ORM\Column(name: 'menu_item_enabled', type: Types::BOOLEAN, nullable: true)]
	private ?bool $enabled = true;

	public function getMenuId(): int
	{
		return (int) ($this->menuId ?? 0);
	}

	public function setMenuId(int $menuId): void
	{
		$this->menuId = $menuId;
	}

	public function getParentId(): ?int
	{
		return null !== $this->parentId ? (int) $this->parentId : null;
	}

	public function setParentId(?int $parentId): void
	{
		$this->parentId = $parentId;
	}

	public function getPosition(): int
	{
		return $this->position ?? 0;
	}

	public function setPosition(int $position): void
	{
		$this->position = $position;
	}

	public function getItemType(): NavigationMenuItemType
	{
		return NavigationMenuItemType::tryFrom((string) $this->itemType) ?? NavigationMenuItemType::CUSTOM_URL;
	}

	public function setItemType(NavigationMenuItemType|string $itemType): void
	{
		$this->itemType = $itemType instanceof NavigationMenuItemType ? $itemType->value : $itemType;
	}

	public function getTargetId(): ?int
	{
		return null !== $this->targetId ? (int) $this->targetId : null;
	}

	public function setTargetId(?int $targetId): void
	{
		$this->targetId = $targetId;
	}

	public function getTargetType(): ?string
	{
		return $this->targetType;
	}

	public function setTargetType(?string $targetType): void
	{
		$this->targetType = null !== $targetType && '' !== trim($targetType) ? strtolower(trim($targetType)) : null;
	}

	public function isEnabled(): bool
	{
		return $this->enabled ?? true;
	}

	public function setEnabled(bool $enabled): void
	{
		$this->enabled = $enabled;
	}

	/** @return string|array<string,mixed>|null */
	public function getRawLabel(): string|array|null
	{
		$val = $this->getProperties()->get('label')?->getValue();

		return is_string($val) || is_array($val) ? $val : null;
	}

	/** @param string|array<string,mixed>|null $label */
	public function setLabel(string|array|null $label): void
	{
		if (null === $label) {
			$this->setProperty('label', '');

			return;
		}
		$this->setProperty('label', is_string($label) ? trim($label) : $label);
	}

	/** @return string|array<string,mixed>|null */
	public function getRawUrl(): string|array|null
	{
		$val = $this->getProperties()->get('url')?->getValue();

		return is_string($val) || is_array($val) ? $val : null;
	}

	/** @param string|array<string,mixed>|null $url */
	public function setUrl(string|array|null $url): void
	{
		if (null === $url) {
			$this->setProperty('url', '');

			return;
		}
		$this->setProperty('url', is_string($url) ? trim($url) : $url);
	}

	/** @return array<string,mixed> */
	public function getOptions(): array
	{
		$val = $this->getProperties()->get('options')?->getValue();

		return is_array($val) ? $val : [];
	}

	/** @param array<string,mixed> $options */
	public function setOptions(array $options): void
	{
		$this->setProperty('options', $options);
	}
}
