<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Search\Enum\SearchMerchandisingTargetAction;
use iikiti\CMS\Search\Repository\SearchMerchandisingTargetRepository;

/**
 * Target object action (pin, boost, demote, hide) belonging to a
 * {@see SearchMerchandisingRule}.
 *
 * Uses a scalar `(object_type, object_id)` reference without a hard FK cascade
 * so deleted or unpublished targets are surfaced in Broken References via
 * `EntityReference`.
 */
#[ORM\Entity(repositoryClass: SearchMerchandisingTargetRepository::class)]
#[ORM\Table(name: 'search_merchandising_targets')]
#[ORM\UniqueConstraint(name: 'uniq_search_merch_targets_rule_obj', columns: ['rule_id', 'object_type', 'object_id'])]
#[ORM\Index(name: 'idx_search_merch_targets_rule_action', columns: ['rule_id', 'action', 'position'])]
#[ORM\Index(name: 'idx_search_merch_targets_object', columns: ['object_type', 'object_id'])]
class SearchMerchandisingTarget
{
	public const MIN_PIN_POSITION = 1;
	public const MAX_PIN_POSITION = 50;
	public const MIN_BOOST_WEIGHT = 1.1;
	public const MAX_BOOST_WEIGHT = 10.0;
	public const MIN_DEMOTE_WEIGHT = 0.05;
	public const MAX_DEMOTE_WEIGHT = 0.95;

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: SearchMerchandisingRule::class, inversedBy: 'targets')]
	#[ORM\JoinColumn(name: 'rule_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private SearchMerchandisingRule $rule;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $action;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 64)]
	private string $objectType;

	#[ORM\Column(name: 'object_id', type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string $objectId;

	#[ORM\Column(type: Types::INTEGER, nullable: true)]
	private ?int $position = null;

	#[ORM\Column(type: Types::FLOAT, nullable: true)]
	private ?float $weight = null;

	public function __construct(
		SearchMerchandisingRule $rule,
		SearchMerchandisingTargetAction $action,
		string $objectType,
		int|string $objectId,
		?int $position = null,
		?float $weight = null,
	) {
		$this->rule = $rule;
		$this->action = $action->value;
		$this->objectType = strtolower(trim($objectType));
		$this->objectId = $objectId;
		$this->position = $position;
		$this->weight = $weight;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getRule(): SearchMerchandisingRule
	{
		return $this->rule;
	}

	public function setRule(SearchMerchandisingRule $rule): static
	{
		$this->rule = $rule;

		return $this;
	}

	public function getAction(): SearchMerchandisingTargetAction
	{
		return SearchMerchandisingTargetAction::from($this->action);
	}

	public function setAction(SearchMerchandisingTargetAction $action): static
	{
		$this->action = $action->value;

		return $this;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function setObjectType(string $objectType): static
	{
		$this->objectType = strtolower(trim($objectType));

		return $this;
	}

	public function getObjectId(): int
	{
		return (int) $this->objectId;
	}

	public function setObjectId(int|string $objectId): static
	{
		$this->objectId = $objectId;

		return $this;
	}

	public function getPosition(): ?int
	{
		return $this->position;
	}

	public function setPosition(?int $position): static
	{
		$this->position = $position;

		return $this;
	}

	public function getWeight(): ?float
	{
		return $this->weight;
	}

	public function setWeight(?float $weight): static
	{
		$this->weight = $weight;

		return $this;
	}
}
