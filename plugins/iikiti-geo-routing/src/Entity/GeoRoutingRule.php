<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\GeoRouting\Repository\GeoRoutingRuleRepository;

/**
 * Site-scoped geo-routing or suggestion rule.
 *
 * Standalone table (justified exception to DbObject, matching `redirect_rules`,
 * documented in `docs/database-objects.md`) for fast indexed lookup during
 * request routing.
 */
#[ORM\Entity(repositoryClass: GeoRoutingRuleRepository::class)]
#[ORM\Table(name: 'geo_routing_rules')]
#[ORM\Index(name: 'idx_geo_routing_rules_site_active', columns: ['site_id', 'enabled', 'priority', 'id'])]
class GeoRoutingRule
{
	public const string PATH_PREFIX = 'prefix';
	public const string PATH_EXACT = 'exact';

	public const string ACTION_REDIRECT = 'redirect';
	public const string ACTION_SUGGEST = 'suggest';
	public const string ACTION_BLOCK = 'block';

	/** @var list<string> */
	public const array VALID_PATH_MATCH_TYPES = [self::PATH_PREFIX, self::PATH_EXACT];

	/** @var list<string> */
	public const array VALID_ACTION_TYPES = [self::ACTION_REDIRECT, self::ACTION_SUGGEST, self::ACTION_BLOCK];

	/** @var list<int> */
	public const array VALID_REDIRECT_STATUS_CODES = [302, 307];

	/** @var list<int> */
	public const array VALID_BLOCK_STATUS_CODES = [403, 451];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 100;

	/** @var list<string> */
	#[ORM\Column(name: 'match_countries', type: Types::JSON)]
	private array $matchCountries = [];

	/** @var list<string> */
	#[ORM\Column(name: 'match_regions', type: Types::JSON)]
	private array $matchRegions = [];

	/** @var list<string> */
	#[ORM\Column(name: 'match_continents', type: Types::JSON)]
	private array $matchContinents = [];

	#[ORM\Column(name: 'match_eu', type: Types::BOOLEAN, nullable: true)]
	private ?bool $matchEu = null;

	#[ORM\Column(name: 'negate_geo', type: Types::BOOLEAN)]
	private bool $negateGeo = false;

	#[ORM\Column(name: 'path_pattern', type: Types::STRING, length: 512)]
	private string $pathPattern = '/';

	#[ORM\Column(name: 'path_match_type', type: Types::STRING, length: 16)]
	private string $pathMatchType = self::PATH_PREFIX;

	#[ORM\Column(name: 'action_type', type: Types::STRING, length: 16)]
	private string $actionType = self::ACTION_SUGGEST;

	#[ORM\Column(name: 'target_url', type: Types::STRING, length: 2048, nullable: true)]
	private ?string $targetUrl = null;

	#[ORM\Column(name: 'status_code', type: Types::SMALLINT)]
	private int $statusCode = 302;

	#[ORM\Column(name: 'suggested_locale', type: Types::STRING, length: 35, nullable: true)]
	private ?string $suggestedLocale = null;

	#[ORM\Column(name: 'suggested_currency', type: Types::STRING, length: 3, nullable: true)]
	private ?string $suggestedCurrency = null;

	#[ORM\Column(name: 'banner_message', type: Types::STRING, length: 500, nullable: true)]
	private ?string $bannerMessage = null;

	#[ORM\Column(name: 'preserve_query_string', type: Types::BOOLEAN)]
	private bool $preserveQueryString = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $name)
	{
		$this->siteId = $siteId;
		$this->name = trim($name);
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = trim($name);
		$this->touch();

		return $this;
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

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = $priority;
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getMatchCountries(): array
	{
		return $this->matchCountries;
	}

	/** @param list<string> $countries */
	public function setMatchCountries(array $countries): self
	{
		$this->matchCountries = $countries;
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getMatchRegions(): array
	{
		return $this->matchRegions;
	}

	/** @param list<string> $regions */
	public function setMatchRegions(array $regions): self
	{
		$this->matchRegions = $regions;
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getMatchContinents(): array
	{
		return $this->matchContinents;
	}

	/** @param list<string> $continents */
	public function setMatchContinents(array $continents): self
	{
		$this->matchContinents = $continents;
		$this->touch();

		return $this;
	}

	public function getMatchEu(): ?bool
	{
		return $this->matchEu;
	}

	public function setMatchEu(?bool $matchEu): self
	{
		$this->matchEu = $matchEu;
		$this->touch();

		return $this;
	}

	public function isNegateGeo(): bool
	{
		return $this->negateGeo;
	}

	public function setNegateGeo(bool $negateGeo): self
	{
		$this->negateGeo = $negateGeo;
		$this->touch();

		return $this;
	}

	public function getPathPattern(): string
	{
		return $this->pathPattern;
	}

	public function setPathPattern(string $pathPattern): self
	{
		$this->pathPattern = '' === trim($pathPattern) ? '/' : trim($pathPattern);
		$this->touch();

		return $this;
	}

	public function getPathMatchType(): string
	{
		return $this->pathMatchType;
	}

	public function setPathMatchType(string $pathMatchType): self
	{
		$this->pathMatchType = $pathMatchType;
		$this->touch();

		return $this;
	}

	public function getActionType(): string
	{
		return $this->actionType;
	}

	public function setActionType(string $actionType): self
	{
		$this->actionType = $actionType;
		$this->touch();

		return $this;
	}

	public function getTargetUrl(): ?string
	{
		return $this->targetUrl;
	}

	public function setTargetUrl(?string $targetUrl): self
	{
		$this->targetUrl = null === $targetUrl || '' === trim($targetUrl) ? null : trim($targetUrl);
		$this->touch();

		return $this;
	}

	public function getStatusCode(): int
	{
		return $this->statusCode;
	}

	public function setStatusCode(int $statusCode): self
	{
		$this->statusCode = $statusCode;
		$this->touch();

		return $this;
	}

	public function getSuggestedLocale(): ?string
	{
		return $this->suggestedLocale;
	}

	public function setSuggestedLocale(?string $suggestedLocale): self
	{
		$this->suggestedLocale = null === $suggestedLocale || '' === trim($suggestedLocale) ? null : trim($suggestedLocale);
		$this->touch();

		return $this;
	}

	public function getSuggestedCurrency(): ?string
	{
		return $this->suggestedCurrency;
	}

	public function setSuggestedCurrency(?string $suggestedCurrency): self
	{
		$this->suggestedCurrency = null === $suggestedCurrency || '' === trim($suggestedCurrency) ? null : strtoupper(trim($suggestedCurrency));
		$this->touch();

		return $this;
	}

	public function getBannerMessage(): ?string
	{
		return $this->bannerMessage;
	}

	public function setBannerMessage(?string $bannerMessage): self
	{
		$this->bannerMessage = null === $bannerMessage || '' === trim($bannerMessage) ? null : trim($bannerMessage);
		$this->touch();

		return $this;
	}

	public function isPreserveQueryString(): bool
	{
		return $this->preserveQueryString;
	}

	public function setPreserveQueryString(bool $preserveQueryString): self
	{
		$this->preserveQueryString = $preserveQueryString;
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
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'name' => $this->name,
			'enabled' => $this->enabled,
			'priority' => $this->priority,
			'matchCountries' => $this->matchCountries,
			'matchRegions' => $this->matchRegions,
			'matchContinents' => $this->matchContinents,
			'matchEu' => $this->matchEu,
			'negateGeo' => $this->negateGeo,
			'pathPattern' => $this->pathPattern,
			'pathMatchType' => $this->pathMatchType,
			'actionType' => $this->actionType,
			'targetUrl' => $this->targetUrl,
			'statusCode' => $this->statusCode,
			'suggestedLocale' => $this->suggestedLocale,
			'suggestedCurrency' => $this->suggestedCurrency,
			'bannerMessage' => $this->bannerMessage,
			'preserveQueryString' => $this->preserveQueryString,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}
}
