<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\LogicalObjectTypeInterface;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;

/**
 * Instance row for a user-defined {@see ContentTypeDefinition} (`ct_<slug>`).
 */
#[ORM\Entity(repositoryClass: CustomContentEntryRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('customcontententry')]
#[PublishableObject(supportsUnpublish: true, publishOnCreate: false)]
class CustomContentEntry extends DbObject implements LogicalObjectTypeInterface
{
	#[ORM\Column(name: 'cce_content_type_slug', type: Types::STRING, length: 64, nullable: true)]
	private ?string $contentTypeSlug = null;

	#[ORM\Column(name: 'cce_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'cce_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $path = null;

	public function getContentTypeSlug(): string
	{
		return $this->contentTypeSlug ?? '';
	}

	public function setContentTypeSlug(string $contentTypeSlug): void
	{
		$this->contentTypeSlug = $contentTypeSlug;
	}

	#[\Override]
	public function getLogicalObjectType(): string
	{
		return 'ct_'.$this->getContentTypeSlug();
	}

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(?string $slug): void
	{
		$this->slug = $slug;
	}

	public function getPath(): ?string
	{
		return $this->path;
	}

	public function setPath(?string $path): void
	{
		$this->path = $path;
	}

	public function getTitle(): string
	{
		$raw = $this->getProperties()->get('title')?->getValue();

		return is_string($raw) ? $raw : ($this->slug ?? '');
	}

	public function setTitle(string $title): void
	{
		$this->setProperty('title', trim($title));
	}
}
