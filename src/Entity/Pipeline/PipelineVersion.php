<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Pipeline;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Pipeline\PipelineVersionRepository;

#[ORM\Entity(repositoryClass: PipelineVersionRepository::class)]
#[ORM\Table(name: 'pipeline_versions')]
class PipelineVersion
{
	public const STATUS_DRAFT = 'draft';
	public const STATUS_PUBLISHED = 'published';
	public const STATUS_ARCHIVED = 'archived';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: Pipeline::class)]
	#[ORM\JoinColumn(name: 'pipeline_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private Pipeline $pipeline;

	#[ORM\Column(name: 'version_number', type: Types::INTEGER)]
	private int $versionNumber;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = self::STATUS_DRAFT;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'graph_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $graphJson;

	#[ORM\Column(name: 'graph_hash', type: Types::STRING, length: 64)]
	private string $graphHash;

	#[ORM\Column(name: 'policy_key', type: Types::STRING, length: 120, nullable: true)]
	private ?string $policyKey = null;

	/** @var list<string> */
	#[ORM\Column(name: 'trigger_keys', type: Types::JSON, options: ['jsonb' => true])]
	private array $triggerKeys = [];

	/** @var list<string> */
	#[ORM\Column(name: 'action_keys', type: Types::JSON, options: ['jsonb' => true])]
	private array $actionKeys = [];

	#[ORM\Column(name: 'created_by', type: Types::BIGINT, nullable: true)]
	private int|string|null $createdBy = null;

	#[ORM\Column(name: 'published_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $publishedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param array<string, mixed> $graphJson
	 * @param list<string>         $triggerKeys
	 * @param list<string>         $actionKeys
	 */
	public function __construct(
		Pipeline $pipeline,
		int $versionNumber,
		array $graphJson,
		string $graphHash,
		array $triggerKeys = [],
		array $actionKeys = [],
		?string $policyKey = null,
		?int $createdBy = null,
	) {
		$this->pipeline = $pipeline;
		$this->versionNumber = $versionNumber;
		$this->graphJson = $graphJson;
		$this->graphHash = $graphHash;
		$this->triggerKeys = $triggerKeys;
		$this->actionKeys = $actionKeys;
		$this->policyKey = $policyKey;
		$this->createdBy = $createdBy;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getPipeline(): Pipeline
	{
		return $this->pipeline;
	}

	public function getVersionNumber(): int
	{
		return $this->versionNumber;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;
		if (self::STATUS_PUBLISHED === $status && null === $this->publishedAt) {
			$this->publishedAt = new \DateTimeImmutable();
		}

		return $this;
	}

	/** @return array<string, mixed> */
	public function getGraphJson(): array
	{
		return $this->graphJson;
	}

	/**
	 * @param array<string, mixed> $graphJson
	 * @param list<string>         $triggerKeys
	 * @param list<string>         $actionKeys
	 */
	public function updateGraph(array $graphJson, string $graphHash, array $triggerKeys, array $actionKeys): self
	{
		$this->graphJson = $graphJson;
		$this->graphHash = $graphHash;
		$this->triggerKeys = $triggerKeys;
		$this->actionKeys = $actionKeys;

		return $this;
	}

	public function getGraphHash(): string
	{
		return $this->graphHash;
	}

	public function getPolicyKey(): ?string
	{
		return $this->policyKey;
	}

	/** @return list<string> */
	public function getTriggerKeys(): array
	{
		return $this->triggerKeys;
	}

	/** @return list<string> */
	public function getActionKeys(): array
	{
		return $this->actionKeys;
	}

	public function getCreatedBy(): ?int
	{
		return null !== $this->createdBy ? (int) $this->createdBy : null;
	}

	public function getPublishedAt(): ?\DateTimeImmutable
	{
		return $this->publishedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
