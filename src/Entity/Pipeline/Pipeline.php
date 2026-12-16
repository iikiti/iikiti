<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Pipeline;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;

#[ORM\Entity(repositoryClass: PipelineRepository::class)]
#[ORM\Table(name: 'pipelines')]
class Pipeline
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId = 0;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $name;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $category;

	#[ORM\Column(name: 'execution_mode', type: Types::STRING, length: 16)]
	private string $executionMode;

	#[ORM\Column(name: 'owner_type', type: Types::STRING, length: 16)]
	private string $ownerType;

	#[ORM\Column(name: 'owner_plugin', type: Types::STRING, length: 120, nullable: true)]
	private ?string $ownerPlugin = null;

	#[ORM\Column(name: 'definition_key', type: Types::STRING, length: 160, nullable: true)]
	private ?string $definitionKey = null;

	#[ORM\Column(name: 'context_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $contextType = null;

	#[ORM\Column(name: 'context_id', type: Types::STRING, length: 120, nullable: true)]
	private ?string $contextId = null;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $enabled = true;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $deletable = true;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $editable = true;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $disableable = true;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $duplicatable = true;

	#[ORM\Column(name: 'current_version_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $currentVersionId = null;

	#[ORM\Column(name: 'draft_version_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $draftVersionId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $slug,
		string $name,
		string $category,
		string $executionMode,
		string $ownerType = 'site',
		?string $ownerPlugin = null,
	) {
		$this->siteId = $siteId;
		$this->slug = $slug;
		$this->name = $name;
		$this->category = $category;
		$this->executionMode = $executionMode;
		$this->ownerType = $ownerType;
		$this->ownerPlugin = $ownerPlugin;
		$this->createdAt = new \DateTimeImmutable();
		$this->updatedAt = $this->createdAt;
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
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
		$this->slug = $slug;
		$this->touch();

		return $this;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = $name;
		$this->touch();

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): self
	{
		$this->description = $description;
		$this->touch();

		return $this;
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function setCategory(string $category): self
	{
		$this->category = $category;
		$this->touch();

		return $this;
	}

	public function getExecutionMode(): string
	{
		return $this->executionMode;
	}

	public function getOwnerType(): string
	{
		return $this->ownerType;
	}

	public function getOwnerPlugin(): ?string
	{
		return $this->ownerPlugin;
	}

	public function getDefinitionKey(): ?string
	{
		return $this->definitionKey;
	}

	public function setDefinitionKey(?string $definitionKey): self
	{
		$this->definitionKey = $definitionKey;
		$this->touch();

		return $this;
	}

	public function getContextType(): ?string
	{
		return $this->contextType;
	}

	public function setContext(?string $contextType, ?string $contextId): self
	{
		$this->contextType = $contextType;
		$this->contextId = $contextId;
		$this->touch();

		return $this;
	}

	public function getContextId(): ?string
	{
		return $this->contextId;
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

	public function isDeletable(): bool
	{
		return $this->deletable;
	}

	public function setDeletable(bool $deletable): self
	{
		$this->deletable = $deletable;
		$this->touch();

		return $this;
	}

	public function isEditable(): bool
	{
		return $this->editable;
	}

	public function setEditable(bool $editable): self
	{
		$this->editable = $editable;
		$this->touch();

		return $this;
	}

	public function isDisableable(): bool
	{
		return $this->disableable;
	}

	public function setDisableable(bool $disableable): self
	{
		$this->disableable = $disableable;
		$this->touch();

		return $this;
	}

	public function isDuplicatable(): bool
	{
		return $this->duplicatable;
	}

	public function setDuplicatable(bool $duplicatable): self
	{
		$this->duplicatable = $duplicatable;
		$this->touch();

		return $this;
	}

	public function getCurrentVersionId(): ?int
	{
		return null !== $this->currentVersionId ? (int) $this->currentVersionId : null;
	}

	public function setCurrentVersionId(?int $currentVersionId): self
	{
		$this->currentVersionId = $currentVersionId;
		$this->touch();

		return $this;
	}

	public function getDraftVersionId(): ?int
	{
		return null !== $this->draftVersionId ? (int) $this->draftVersionId : null;
	}

	public function setDraftVersionId(?int $draftVersionId): self
	{
		$this->draftVersionId = $draftVersionId;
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
		$this->updatedAt = new \DateTimeImmutable();
	}
}
