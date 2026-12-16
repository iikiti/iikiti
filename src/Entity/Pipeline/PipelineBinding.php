<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Pipeline;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Pipeline\PipelineBindingRepository;

#[ORM\Entity(repositoryClass: PipelineBindingRepository::class)]
#[ORM\Table(name: 'pipeline_bindings')]
class PipelineBinding
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId;

	#[ORM\ManyToOne(targetEntity: Pipeline::class)]
	#[ORM\JoinColumn(name: 'pipeline_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private Pipeline $pipeline;

	#[ORM\Column(name: 'context_type', type: Types::STRING, length: 64)]
	private string $contextType;

	#[ORM\Column(name: 'context_id', type: Types::STRING, length: 120)]
	private string $contextId;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'overrides_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $overridesJson = [];

	#[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
	private int $priority = 0;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string, mixed> $overridesJson
	 */
	public function __construct(
		int $siteId,
		Pipeline $pipeline,
		string $contextType,
		string $contextId,
		array $overridesJson = [],
		int $priority = 0,
	) {
		$this->siteId = $siteId;
		$this->pipeline = $pipeline;
		$this->contextType = $contextType;
		$this->contextId = $contextId;
		$this->overridesJson = $overridesJson;
		$this->priority = $priority;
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

	public function getPipeline(): Pipeline
	{
		return $this->pipeline;
	}

	public function getContextType(): string
	{
		return $this->contextType;
	}

	public function getContextId(): string
	{
		return $this->contextId;
	}

	/** @return array<string, mixed> */
	public function getOverridesJson(): array
	{
		return $this->overridesJson;
	}

	/** @param array<string, mixed> $overridesJson */
	public function setOverridesJson(array $overridesJson): self
	{
		$this->overridesJson = $overridesJson;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = $priority;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->updatedAt = new \DateTimeImmutable();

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
}
