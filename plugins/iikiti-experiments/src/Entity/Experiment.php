<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'experiments')]
class Experiment
{
	public const string KIND_AB_TEST = 'ab_test';
	public const string KIND_PERSONALIZATION = 'personalization';

	public const string SCOPE_BLOCK = 'block';
	public const string SCOPE_PAGE = 'page';
	public const string SCOPE_POPUP = 'popup';

	public const string STATUS_DRAFT = 'draft';
	public const string STATUS_SCHEDULED = 'scheduled';
	public const string STATUS_RUNNING = 'running';
	public const string STATUS_PAUSED = 'paused';
	public const string STATUS_COMPLETED = 'completed';
	public const string STATUS_ARCHIVED = 'archived';

	public const string DELIVERY_SWAP = 'swap';
	public const string DELIVERY_REDIRECT = 'redirect';

	/** @var list<string> */
	public const array VALID_KINDS = [self::KIND_AB_TEST, self::KIND_PERSONALIZATION];

	/** @var list<string> */
	public const array VALID_SCOPES = [self::SCOPE_BLOCK, self::SCOPE_PAGE, self::SCOPE_POPUP];

	/** @var list<string> */
	public const array VALID_STATUSES = [
		self::STATUS_DRAFT,
		self::STATUS_SCHEDULED,
		self::STATUS_RUNNING,
		self::STATUS_PAUSED,
		self::STATUS_COMPLETED,
		self::STATUS_ARCHIVED,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 128)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $name;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $kind = self::KIND_AB_TEST;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $scope = self::SCOPE_BLOCK;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = self::STATUS_DRAFT;

	#[ORM\Column(name: 'target_object_id', type: Types::BIGINT, nullable: true)]
	private ?int $targetObjectId = null;

	#[ORM\Column(name: 'target_block_id', type: Types::STRING, length: 128, nullable: true)]
	private ?string $targetBlockId = null;

	#[ORM\Column(name: 'exclusion_group', type: Types::STRING, length: 64, nullable: true)]
	private ?string $exclusionGroup = null;

	#[ORM\Column(name: 'delivery_mode', type: Types::STRING, length: 16)]
	private string $deliveryMode = self::DELIVERY_SWAP;

	#[ORM\Column(name: 'traffic_allocation_bps', type: Types::INTEGER)]
	private int $trafficAllocationBps = 10000;

	#[ORM\Column(name: 'min_sample_size', type: Types::INTEGER)]
	private int $minSampleSize = 100;

	#[ORM\Column(name: 'confidence_level', type: Types::SMALLINT)]
	private int $confidenceLevel = 95;

	#[ORM\Column(name: 'bucketing_salt', type: Types::STRING, length: 64)]
	private string $bucketingSalt;

	#[ORM\Column(name: 'winner_variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $winnerVariantId = null;

	#[ORM\Column(name: 'start_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startAt = null;

	#[ORM\Column(name: 'end_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endAt = null;

	#[ORM\Column(name: 'created_by_id', type: Types::BIGINT, nullable: true)]
	private ?int $createdById = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/** @var Collection<int, ExperimentVariant> */
	#[ORM\OneToMany(targetEntity: ExperimentVariant::class, mappedBy: 'experiment', cascade: ['persist', 'remove'], orphanRemoval: true)]
	#[ORM\OrderBy(['priority' => \SortDirection::Ascending, 'id' => \SortDirection::Ascending])]
	private Collection $variants;

	/** @var Collection<int, ExperimentGoal> */
	#[ORM\OneToMany(targetEntity: ExperimentGoal::class, mappedBy: 'experiment', cascade: ['persist', 'remove'], orphanRemoval: true)]
	#[ORM\OrderBy(['isPrimary' => \SortDirection::Descending, 'id' => \SortDirection::Ascending])]
	private Collection $goals;

	public function __construct(int $siteId, string $slug, string $name, string $kind = self::KIND_AB_TEST, string $scope = self::SCOPE_BLOCK)
	{
		$this->siteId = $siteId;
		$this->slug = $slug;
		$this->name = $name;
		$this->kind = $kind;
		$this->scope = $scope;
		$this->bucketingSalt = bin2hex(random_bytes(16));
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
		$this->variants = new ArrayCollection();
		$this->goals = new ArrayCollection();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): void
	{
		$this->slug = $slug;
		$this->touch();
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): void
	{
		$this->name = $name;
		$this->touch();
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): void
	{
		$this->description = $description;
		$this->touch();
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	public function setKind(string $kind): void
	{
		$this->kind = $kind;
		$this->touch();
	}

	public function getScope(): string
	{
		return $this->scope;
	}

	public function setScope(string $scope): void
	{
		$this->scope = $scope;
		$this->touch();
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): void
	{
		$this->status = $status;
		$this->touch();
	}

	public function getTargetObjectId(): ?int
	{
		return $this->targetObjectId;
	}

	public function setTargetObjectId(?int $targetObjectId): void
	{
		$this->targetObjectId = $targetObjectId;
		$this->touch();
	}

	public function getTargetBlockId(): ?string
	{
		return $this->targetBlockId;
	}

	public function setTargetBlockId(?string $targetBlockId): void
	{
		$this->targetBlockId = $targetBlockId;
		$this->touch();
	}

	public function getExclusionGroup(): ?string
	{
		return $this->exclusionGroup;
	}

	public function setExclusionGroup(?string $exclusionGroup): void
	{
		$this->exclusionGroup = $exclusionGroup;
		$this->touch();
	}

	public function getDeliveryMode(): string
	{
		return $this->deliveryMode;
	}

	public function setDeliveryMode(string $deliveryMode): void
	{
		$this->deliveryMode = $deliveryMode;
		$this->touch();
	}

	public function getTrafficAllocationBps(): int
	{
		return $this->trafficAllocationBps;
	}

	public function setTrafficAllocationBps(int $trafficAllocationBps): void
	{
		$this->trafficAllocationBps = max(0, min(10000, $trafficAllocationBps));
		$this->touch();
	}

	public function getMinSampleSize(): int
	{
		return $this->minSampleSize;
	}

	public function setMinSampleSize(int $minSampleSize): void
	{
		$this->minSampleSize = max(1, $minSampleSize);
		$this->touch();
	}

	public function getConfidenceLevel(): int
	{
		return $this->confidenceLevel;
	}

	public function setConfidenceLevel(int $confidenceLevel): void
	{
		$this->confidenceLevel = in_array($confidenceLevel, [90, 95, 99], true) ? $confidenceLevel : 95;
		$this->touch();
	}

	public function getBucketingSalt(): string
	{
		return $this->bucketingSalt;
	}

	public function setBucketingSalt(string $bucketingSalt): void
	{
		$this->bucketingSalt = $bucketingSalt;
		$this->touch();
	}

	public function getWinnerVariantId(): ?int
	{
		return $this->winnerVariantId;
	}

	public function setWinnerVariantId(?int $winnerVariantId): void
	{
		$this->winnerVariantId = $winnerVariantId;
		$this->touch();
	}

	public function getStartAt(): ?\DateTimeImmutable
	{
		return $this->startAt;
	}

	public function setStartAt(?\DateTimeImmutable $startAt): void
	{
		$this->startAt = $startAt;
		$this->touch();
	}

	public function getEndAt(): ?\DateTimeImmutable
	{
		return $this->endAt;
	}

	public function setEndAt(?\DateTimeImmutable $endAt): void
	{
		$this->endAt = $endAt;
		$this->touch();
	}

	public function getCreatedById(): ?int
	{
		return $this->createdById;
	}

	public function setCreatedById(?int $createdById): void
	{
		$this->createdById = $createdById;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/** @return Collection<int, ExperimentVariant> */
	public function getVariants(): Collection
	{
		return $this->variants;
	}

	public function addVariant(ExperimentVariant $variant): void
	{
		if (!$this->variants->contains($variant)) {
			$this->variants->add($variant);
		}
		$this->touch();
	}

	public function clearVariants(): void
	{
		$this->variants->clear();
		$this->touch();
	}

	/** @return Collection<int, ExperimentGoal> */
	public function getGoals(): Collection
	{
		return $this->goals;
	}

	public function addGoal(ExperimentGoal $goal): void
	{
		if (!$this->goals->contains($goal)) {
			$this->goals->add($goal);
		}
		$this->touch();
	}

	public function clearGoals(): void
	{
		$this->goals->clear();
		$this->touch();
	}

	public function getControlVariant(): ?ExperimentVariant
	{
		foreach ($this->variants as $variant) {
			if ($variant->isControl()) {
				return $variant;
			}
		}

		return null;
	}

	public function findVariantByKey(string $variantKey): ?ExperimentVariant
	{
		foreach ($this->variants as $variant) {
			if ($variant->getVariantKey() === $variantKey) {
				return $variant;
			}
		}

		return null;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
