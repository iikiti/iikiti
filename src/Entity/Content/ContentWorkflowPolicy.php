<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Repository\Content\ContentWorkflowPolicyRepository;

#[ORM\Entity(repositoryClass: ContentWorkflowPolicyRepository::class)]
#[ORM\Table(name: 'content_workflow_policies')]
#[ORM\UniqueConstraint(name: 'uniq_cwp_site_type', columns: ['site_id', 'object_type'])]
class ContentWorkflowPolicy
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int|string $siteId;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 64)]
	private string $objectType;

	#[ORM\ManyToOne(targetEntity: WorkflowDefinition::class)]
	#[ORM\JoinColumn(name: 'default_workflow_definition_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
	private WorkflowDefinition $defaultWorkflowDefinition;

	/** @var list<int> */
	#[ORM\Column(name: 'allowed_workflow_definition_ids', type: Types::JSON)]
	private array $allowedWorkflowDefinitionIds = [];

	#[ORM\Column(name: 'allow_editor_selection', type: Types::BOOLEAN, options: ['default' => true])]
	private bool $allowEditorSelection = true;

	#[ORM\Column(name: 'updated_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $updatedByUserId = null;

	#[ORM\Version]
	#[ORM\Column(name: 'lock_version', type: Types::INTEGER, options: ['default' => 1])]
	private int $lockVersion = 1;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/** @param list<int> $allowedWorkflowDefinitionIds */
	public function __construct(
		int|string $siteId,
		string $objectType,
		WorkflowDefinition $defaultWorkflowDefinition,
		array $allowedWorkflowDefinitionIds = [],
		bool $allowEditorSelection = true,
		int|string|null $updatedByUserId = null,
	) {
		$this->siteId = $siteId;
		$this->objectType = strtolower(trim($objectType));
		$this->defaultWorkflowDefinition = $defaultWorkflowDefinition;
		$this->setAllowedWorkflowDefinitionIds($allowedWorkflowDefinitionIds);
		$this->allowEditorSelection = $allowEditorSelection;
		$this->updatedByUserId = $updatedByUserId;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->updatedAt = $this->createdAt;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function getDefaultWorkflowDefinition(): WorkflowDefinition
	{
		return $this->defaultWorkflowDefinition;
	}

	public function setDefaultWorkflowDefinition(WorkflowDefinition $definition): void
	{
		$this->defaultWorkflowDefinition = $definition;
		$this->ensureDefaultIncluded();
		$this->touch();
	}

	/** @return list<int> */
	public function getAllowedWorkflowDefinitionIds(): array
	{
		return $this->allowedWorkflowDefinitionIds;
	}

	/** @param list<int> $ids */
	public function setAllowedWorkflowDefinitionIds(array $ids): void
	{
		$normalized = array_values(array_unique(array_map('intval', $ids)));
		$this->allowedWorkflowDefinitionIds = $normalized;
		$this->ensureDefaultIncluded();
		$this->touch();
	}

	public function isAllowEditorSelection(): bool
	{
		return $this->allowEditorSelection;
	}

	public function setAllowEditorSelection(bool $allow): void
	{
		$this->allowEditorSelection = $allow;
		$this->touch();
	}

	public function getUpdatedByUserId(): ?int
	{
		return null === $this->updatedByUserId ? null : (int) $this->updatedByUserId;
	}

	public function setUpdatedByUserId(int|string|null $userId): void
	{
		$this->updatedByUserId = $userId;
		$this->touch();
	}

	public function getLockVersion(): int
	{
		return $this->lockVersion;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function ensureDefaultIncluded(): void
	{
		$defaultId = (int) ($this->defaultWorkflowDefinition->getId() ?? 0);
		if ($defaultId > 0 && !in_array($defaultId, $this->allowedWorkflowDefinitionIds, true)) {
			array_unshift($this->allowedWorkflowDefinitionIds, $defaultId);
		}
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
