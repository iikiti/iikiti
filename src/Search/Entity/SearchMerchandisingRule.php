<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Search\Enum\SearchMerchandisingMatchType;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;

/**
 * Per-site query merchandising rule governing pinned/boosted/demoted/hidden
 * results and optional scheduled structured search banners.
 *
 * Strictly site-scoped (`site_id > 0`) because targets reference site-scoped objects.
 */
#[ORM\Entity(repositoryClass: SearchMerchandisingRuleRepository::class)]
#[ORM\Table(name: 'search_merchandising_rules')]
#[ORM\Index(name: 'idx_search_merch_rules_site_active', columns: ['site_id', 'enabled', 'priority', 'id'])]
class SearchMerchandisingRule
{
	public const MAX_REGEX_LENGTH = 200;
	public const MAX_PATTERN_LENGTH = 255;

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string $siteId;

	#[ORM\Column(name: 'index_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $indexSlug;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $name;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
	private bool $enabled = true;

	#[ORM\Column(type: Types::INTEGER, options: ['default' => 100])]
	private int $priority = 100;

	#[ORM\Column(name: 'match_type', type: Types::STRING, length: 24)]
	private string $matchType;

	#[ORM\Column(name: 'query_pattern', type: Types::STRING, length: 255, options: ['default' => ''])]
	private string $queryPattern = '';

	#[ORM\Column(name: 'starts_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startsAt = null;

	#[ORM\Column(name: 'ends_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endsAt = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'banner_config', type: Types::JSON, nullable: true)]
	private ?array $bannerConfig = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/** @var Collection<int, SearchMerchandisingTarget> */
	#[ORM\OneToMany(targetEntity: SearchMerchandisingTarget::class, mappedBy: 'rule', cascade: ['persist', 'remove'], orphanRemoval: true)]
	private Collection $targets;

	public function __construct(
		int|string $siteId,
		string $name,
		SearchMerchandisingMatchType $matchType,
		string $queryPattern = '',
		?string $indexSlug = null,
		int $priority = 100,
		bool $enabled = true,
	) {
		$this->siteId = $siteId;
		$this->name = $name;
		$this->matchType = $matchType->value;
		$this->queryPattern = $queryPattern;
		$this->indexSlug = null !== $indexSlug && '' !== trim($indexSlug) ? strtolower(trim($indexSlug)) : null;
		$this->priority = $priority;
		$this->enabled = $enabled;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->updatedAt = $this->createdAt;
		$this->targets = new ArrayCollection();
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function setSiteId(int|string $siteId): static
	{
		$this->siteId = $siteId;
		$this->touch();

		return $this;
	}

	public function getIndexSlug(): ?string
	{
		return $this->indexSlug;
	}

	public function setIndexSlug(?string $indexSlug): static
	{
		$this->indexSlug = null !== $indexSlug && '' !== trim($indexSlug) ? strtolower(trim($indexSlug)) : null;
		$this->touch();

		return $this;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): static
	{
		$this->name = $name;
		$this->touch();

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): static
	{
		$this->description = $description;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): static
	{
		$this->enabled = $enabled;
		$this->touch();

		return $this;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): static
	{
		$this->priority = $priority;
		$this->touch();

		return $this;
	}

	public function getMatchType(): SearchMerchandisingMatchType
	{
		return SearchMerchandisingMatchType::from($this->matchType);
	}

	public function setMatchType(SearchMerchandisingMatchType $matchType): static
	{
		$this->matchType = $matchType->value;
		$this->touch();

		return $this;
	}

	public function getQueryPattern(): string
	{
		return $this->queryPattern;
	}

	public function setQueryPattern(string $queryPattern): static
	{
		$this->queryPattern = $queryPattern;
		$this->touch();

		return $this;
	}

	public function getStartsAt(): ?\DateTimeImmutable
	{
		return $this->startsAt;
	}

	public function setStartsAt(?\DateTimeImmutable $startsAt): static
	{
		$this->startsAt = $startsAt;
		$this->touch();

		return $this;
	}

	public function getEndsAt(): ?\DateTimeImmutable
	{
		return $this->endsAt;
	}

	public function setEndsAt(?\DateTimeImmutable $endsAt): static
	{
		$this->endsAt = $endsAt;
		$this->touch();

		return $this;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getBannerConfig(): ?array
	{
		return $this->bannerConfig;
	}

	/**
	 * @param array<string, mixed>|null $bannerConfig
	 */
	public function setBannerConfig(?array $bannerConfig): static
	{
		$this->bannerConfig = $bannerConfig;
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

	/**
	 * @return Collection<int, SearchMerchandisingTarget>
	 */
	public function getTargets(): Collection
	{
		return $this->targets;
	}

	public function addTarget(SearchMerchandisingTarget $target): static
	{
		if (!$this->targets->contains($target)) {
			$this->targets->add($target);
			$target->setRule($this);
			$this->touch();
		}

		return $this;
	}

	public function removeTarget(SearchMerchandisingTarget $target): static
	{
		if ($this->targets->removeElement($target)) {
			$this->touch();
		}

		return $this;
	}

	public function clearTargets(): static
	{
		$this->targets->clear();
		$this->touch();

		return $this;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
