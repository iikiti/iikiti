<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Repository\Content\WorkflowRecommendationStateRepository;

#[ORM\Entity(repositoryClass: WorkflowRecommendationStateRepository::class)]
#[ORM\Table(name: 'workflow_recommendation_states')]
class WorkflowRecommendationState
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int|string $siteId;

	#[ORM\ManyToOne(targetEntity: WorkflowDefinition::class)]
	#[ORM\JoinColumn(name: 'definition_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
	private ?WorkflowDefinition $definition;

	#[ORM\Column(name: 'plugin_slug', type: Types::STRING, length: 128)]
	private string $pluginSlug;

	#[ORM\Column(name: 'recommendation_key', type: Types::STRING, length: 128)]
	private string $recommendationKey;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status;

	#[ORM\Column(name: 'applied_version', type: Types::INTEGER, nullable: true)]
	private ?int $appliedVersion;

	#[ORM\Column(name: 'acted_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $actedByUserId;

	#[ORM\Column(name: 'acted_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $actedAt;

	public function __construct(
		int|string $siteId,
		?WorkflowDefinition $definition,
		string $pluginSlug,
		string $recommendationKey,
		string $status,
		?int $appliedVersion = null,
		int|string|null $actedByUserId = null,
	) {
		$this->siteId = $siteId;
		$this->definition = $definition;
		$this->pluginSlug = $pluginSlug;
		$this->recommendationKey = $recommendationKey;
		$this->status = $status;
		$this->appliedVersion = $appliedVersion;
		$this->actedByUserId = $actedByUserId;
		$this->actedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getDefinition(): ?WorkflowDefinition
	{
		return $this->definition;
	}

	public function getPluginSlug(): string
	{
		return $this->pluginSlug;
	}

	public function getRecommendationKey(): string
	{
		return $this->recommendationKey;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getAppliedVersion(): ?int
	{
		return $this->appliedVersion;
	}

	public function getActedByUserId(): ?int
	{
		return null === $this->actedByUserId ? null : (int) $this->actedByUserId;
	}

	public function getActedAt(): \DateTimeImmutable
	{
		return $this->actedAt;
	}
}
