<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'experiment_variants')]
class ExperimentVariant
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\ManyToOne(targetEntity: Experiment::class, inversedBy: 'variants')]
	#[ORM\JoinColumn(name: 'experiment_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private Experiment $experiment;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'variant_key', type: Types::STRING, length: 64)]
	private string $variantKey;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $label;

	#[ORM\Column(name: 'is_control', type: Types::BOOLEAN)]
	private bool $isControl = false;

	#[ORM\Column(name: 'weight_bps', type: Types::INTEGER)]
	private int $weightBps = 5000;

	#[ORM\Column(type: Types::INTEGER)]
	private int $priority = 0;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'rules_json', type: Types::JSON)]
	private array $rulesJson = [];

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'payload_json', type: Types::JSON)]
	private array $payloadJson = [];

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		Experiment $experiment,
		string $variantKey,
		string $label,
		bool $isControl = false,
		int $weightBps = 5000,
		int $priority = 0,
	) {
		$this->experiment = $experiment;
		$this->siteId = $experiment->getSiteId();
		$this->variantKey = $variantKey;
		$this->label = $label;
		$this->isControl = $isControl;
		$this->weightBps = max(0, min(10000, $weightBps));
		$this->priority = $priority;
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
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

	public function getVariantKey(): string
	{
		return $this->variantKey;
	}

	public function setVariantKey(string $variantKey): void
	{
		$this->variantKey = $variantKey;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function setLabel(string $label): void
	{
		$this->label = $label;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function isControl(): bool
	{
		return $this->isControl;
	}

	public function setIsControl(bool $isControl): void
	{
		$this->isControl = $isControl;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getWeightBps(): int
	{
		return $this->weightBps;
	}

	public function setWeightBps(int $weightBps): void
	{
		$this->weightBps = max(0, min(10000, $weightBps));
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): void
	{
		$this->priority = $priority;
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return array<string, mixed> */
	public function getRulesJson(): array
	{
		return $this->rulesJson;
	}

	/** @param array<string, mixed> $rulesJson */
	public function setRulesJson(array $rulesJson): void
	{
		$this->rulesJson = $rulesJson;
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return array<string, mixed> */
	public function getPayloadJson(): array
	{
		return $this->payloadJson;
	}

	/** @param array<string, mixed> $payloadJson */
	public function setPayloadJson(array $payloadJson): void
	{
		$this->payloadJson = $payloadJson;
		$this->updatedAt = new \DateTimeImmutable();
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
