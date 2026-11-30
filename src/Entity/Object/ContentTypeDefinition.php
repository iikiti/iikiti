<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;

/**
 * Defines a user-authored Custom Content Type (`ct_<slug>`) and its field
 * schema, visibility (`site_id > 0` or `site_id = 0` global), and optional
 * public route prefix.
 */
#[ORM\Entity(repositoryClass: ContentTypeDefinitionRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('contenttypedefinition')]
class ContentTypeDefinition extends DbObject
{
	public const SITE_SPECIFIC = false;

	#[ORM\Column(name: 'ct_slug', type: Types::STRING, length: 64, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'ct_label', type: Types::STRING, length: 128, nullable: true)]
	private ?string $label = null;

	#[ORM\Column(name: 'ct_plural_label', type: Types::STRING, length: 128, nullable: true)]
	private ?string $pluralLabel = null;

	#[ORM\Column(name: 'ct_has_public_routes', type: Types::BOOLEAN, nullable: true)]
	private ?bool $hasPublicRoutes = true;

	#[ORM\Column(name: 'ct_route_prefix', type: Types::STRING, length: 128, nullable: true)]
	private ?string $routePrefix = null;

	#[ORM\Column(name: 'ct_is_publishable', type: Types::BOOLEAN, nullable: true)]
	private ?bool $isPublishable = true;

	#[ORM\Column(name: 'ct_schema_version', type: Types::INTEGER, nullable: true)]
	private ?int $schemaVersion = 1;

	public function getSlug(): string
	{
		return $this->slug ?? '';
	}

	public function setSlug(string $slug): void
	{
		$this->slug = $slug;
	}

	public function getLogicalObjectType(): string
	{
		return 'ct_'.$this->getSlug();
	}

	public function getLabel(): string
	{
		return $this->label ?? '';
	}

	public function setLabel(string $label): void
	{
		$this->label = $label;
	}

	public function getPluralLabel(): string
	{
		return $this->pluralLabel ?? (null !== $this->label && '' !== $this->label ? $this->label.'s' : '');
	}

	public function setPluralLabel(string $pluralLabel): void
	{
		$this->pluralLabel = $pluralLabel;
	}

	public function hasPublicRoutes(): bool
	{
		return $this->hasPublicRoutes ?? true;
	}

	public function setHasPublicRoutes(bool $hasPublicRoutes): void
	{
		$this->hasPublicRoutes = $hasPublicRoutes;
	}

	public function getRoutePrefix(): ?string
	{
		return $this->routePrefix;
	}

	public function setRoutePrefix(?string $routePrefix): void
	{
		$this->routePrefix = $routePrefix;
	}

	public function isPublishableType(): bool
	{
		return $this->isPublishable ?? true;
	}

	public function setIsPublishableType(bool $isPublishable): void
	{
		$this->isPublishable = $isPublishable;
	}

	public function getSchemaVersion(): int
	{
		return $this->schemaVersion ?? 1;
	}

	public function setSchemaVersion(int $schemaVersion): void
	{
		$this->schemaVersion = $schemaVersion;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function getFieldSchema(): array
	{
		$raw = $this->getProperties()->get('field_schema')?->getValue();

		return is_array($raw) ? array_values($raw) : [];
	}

	/**
	 * @param list<array<string, mixed>> $fields
	 */
	public function setFieldSchema(array $fields): void
	{
		$this->setProperty('field_schema', $fields);
	}
}
