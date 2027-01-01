<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Doctrine\Attribute\SiteScopedTable;

/**
 * Inheritance root for isolated, site-scoped CMS objects stored in
 * `site_{id}_objects` / `site_{id}_object_lookup` with NO `site_id` column.
 *
 * Cross-boundary references (such as `creatorId` referencing a global `User`)
 * are stored as scalar BIGINT identifiers without cross-table foreign keys.
 */
#[ORM\MappedSuperclass]
#[SiteScopedTable('object_lookup')]
abstract class SiteDbObject
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	protected int|string|null $id = null;

	#[ORM\Column(type: Types::STRING, length: 36, unique: true)]
	protected string $uuid = '';

	#[ORM\Column(name: 'created_date', type: Types::DATETIME_IMMUTABLE)]
	protected \DateTimeImmutable $createdDate;

	#[ORM\Column(name: 'modified_date', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	protected ?\DateTimeImmutable $modifiedDate = null;

	#[ORM\Column(name: 'creator_id', type: Types::BIGINT, nullable: true)]
	protected ?int $creatorId = null;

	#[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
	protected ?string $status = null;

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getUuid(): string
	{
		return $this->uuid;
	}

	public function assignUuid(string $uuid): static
	{
		$this->uuid = $uuid;

		return $this;
	}

	public function getCreatedDate(): \DateTimeImmutable
	{
		return $this->createdDate;
	}

	public function setCreatedDate(\DateTimeImmutable $createdDate): static
	{
		$this->createdDate = $createdDate;

		return $this;
	}

	public function getModifiedDate(): ?\DateTimeImmutable
	{
		return $this->modifiedDate;
	}

	public function setModifiedDate(?\DateTimeImmutable $modifiedDate): static
	{
		$this->modifiedDate = $modifiedDate;

		return $this;
	}

	public function getCreatorId(): ?int
	{
		return $this->creatorId;
	}

	public function setCreatorId(?int $creatorId): static
	{
		$this->creatorId = $creatorId;

		return $this;
	}

	public function getStatus(): ?string
	{
		return $this->status;
	}

	public function setStatus(?string $status): static
	{
		$this->status = $status;

		return $this;
	}
}
