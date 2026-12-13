<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'experiment_goals')]
class ExperimentGoal
{
	public const string TYPE_FORM_SUBMIT = 'form_submit';
	public const string TYPE_CTA_CLICK = 'cta_click';
	public const string TYPE_CHECKOUT_ORDER = 'checkout_order';
	public const string TYPE_PAGE_VIEW = 'page_view';

	/** @var list<string> */
	public const array VALID_TYPES = [
		self::TYPE_FORM_SUBMIT,
		self::TYPE_CTA_CLICK,
		self::TYPE_CHECKOUT_ORDER,
		self::TYPE_PAGE_VIEW,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\ManyToOne(targetEntity: Experiment::class, inversedBy: 'goals')]
	#[ORM\JoinColumn(name: 'experiment_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private Experiment $experiment;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'goal_key', type: Types::STRING, length: 64)]
	private string $goalKey;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $label;

	#[ORM\Column(name: 'goal_type', type: Types::STRING, length: 32)]
	private string $goalType;

	#[ORM\Column(name: 'is_primary', type: Types::BOOLEAN)]
	private bool $isPrimary = false;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'config_json', type: Types::JSON)]
	private array $configJson = [];

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/** @param array<string, mixed> $configJson */
	public function __construct(
		Experiment $experiment,
		string $goalKey,
		string $label,
		string $goalType,
		bool $isPrimary = false,
		array $configJson = [],
	) {
		$this->experiment = $experiment;
		$this->siteId = $experiment->getSiteId();
		$this->goalKey = $goalKey;
		$this->label = $label;
		$this->goalType = $goalType;
		$this->isPrimary = $isPrimary;
		$this->configJson = $configJson;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getExperiment(): Experiment
	{
		return $this->experiment;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getGoalKey(): string
	{
		return $this->goalKey;
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function setLabel(string $label): void
	{
		$this->label = $label;
	}

	public function getGoalType(): string
	{
		return $this->goalType;
	}

	public function setGoalType(string $goalType): void
	{
		$this->goalType = $goalType;
	}

	public function isPrimary(): bool
	{
		return $this->isPrimary;
	}

	public function setIsPrimary(bool $isPrimary): void
	{
		$this->isPrimary = $isPrimary;
	}

	/** @return array<string, mixed> */
	public function getConfigJson(): array
	{
		return $this->configJson;
	}

	/** @param array<string, mixed> $configJson */
	public function setConfigJson(array $configJson): void
	{
		$this->configJson = $configJson;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
