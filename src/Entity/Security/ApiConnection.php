<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Security;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Custom scoped API / MCP connection with granular abilities, optional explicit
 * deny rules, sudo-authorized high-privilege abilities, site scope, and optional
 * IP allowlist / expiration.
 *
 * Raw tokens are returned once at creation/rotation and stored solely as SHA-256
 * hashes in `token_hash`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_connections')]
#[ORM\Index(name: 'idx_api_connections_owner', columns: ['owner_user_id'])]
#[ORM\Index(name: 'idx_api_connections_revoked', columns: ['revoked_at'])]
class ApiConnection
{
	public const PREFIX_API = 'iik_api_';
	public const PREFIX_MCP = 'iik_mcp_';

	public const CHANNEL_API = 'api';
	public const CHANNEL_MCP = 'mcp';
	public const CHANNEL_BOTH = 'both';

	public const SITE_SCOPE_ALL = 'all';
	public const SITE_SCOPE_SPECIFIC = 'specific';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(type: Types::STRING, length: 36, unique: true)]
	private string $uuid;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(name: 'owner_user_id', type: Types::BIGINT)]
	private int $ownerUserId;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT)]
	private int $createdByUserId;

	#[ORM\Column(type: Types::STRING, length: 16, options: ['default' => self::CHANNEL_BOTH])]
	private string $channel;

	#[ORM\Column(name: 'token_prefix', type: Types::STRING, length: 24)]
	private string $tokenPrefix;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true)]
	private string $tokenHash;

	/** @var list<string> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $abilities;

	/** @var list<string> */
	#[ORM\Column(name: 'denied_abilities', type: Types::JSON, options: ['jsonb' => true])]
	private array $deniedAbilities;

	/** @var list<string> */
	#[ORM\Column(name: 'granted_sudo_abilities', type: Types::JSON, options: ['jsonb' => true])]
	private array $grantedSudoAbilities;

	#[ORM\Column(name: 'site_scope', type: Types::STRING, length: 16, options: ['default' => self::SITE_SCOPE_ALL])]
	private string $siteScope;

	/** @var list<int> */
	#[ORM\Column(name: 'allowed_site_ids', type: Types::JSON, options: ['jsonb' => true])]
	private array $allowedSiteIds;

	/** @var list<string> */
	#[ORM\Column(name: 'ip_allowlist', type: Types::JSON, options: ['jsonb' => true])]
	private array $ipAllowlist;

	#[ORM\Column(name: 'rate_limit_per_minute', type: Types::INTEGER, nullable: true)]
	private ?int $rateLimitPerMinute = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	#[ORM\Column(name: 'last_used_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastUsedAt = null;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<string> $abilities
	 * @param list<string> $deniedAbilities
	 * @param list<string> $grantedSudoAbilities
	 * @param list<int>    $allowedSiteIds
	 * @param list<string> $ipAllowlist
	 */
	public function __construct(
		string $uuid,
		string $name,
		int $ownerUserId,
		int $createdByUserId,
		string $channel,
		string $tokenPrefix,
		string $tokenHash,
		array $abilities,
		array $deniedAbilities = [],
		array $grantedSudoAbilities = [],
		string $siteScope = self::SITE_SCOPE_ALL,
		array $allowedSiteIds = [],
		array $ipAllowlist = [],
		?\DateTimeImmutable $expiresAt = null,
		?string $description = null,
		?int $rateLimitPerMinute = null,
	) {
		if (!in_array($channel, [self::CHANNEL_API, self::CHANNEL_MCP, self::CHANNEL_BOTH], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid API connection channel "%s".', $channel));
		}
		if (!in_array($siteScope, [self::SITE_SCOPE_ALL, self::SITE_SCOPE_SPECIFIC], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid site scope "%s".', $siteScope));
		}

		$this->uuid = $uuid;
		$this->name = trim($name);
		$this->description = $description;
		$this->ownerUserId = $ownerUserId;
		$this->createdByUserId = $createdByUserId;
		$this->channel = $channel;
		$this->tokenPrefix = $tokenPrefix;
		$this->tokenHash = $tokenHash;
		$this->abilities = array_values(array_unique($abilities));
		$this->deniedAbilities = array_values(array_unique($deniedAbilities));
		$this->grantedSudoAbilities = array_values(array_unique($grantedSudoAbilities));
		$this->siteScope = $siteScope;
		$this->allowedSiteIds = array_values(array_unique(array_map('intval', $allowedSiteIds)));
		$this->ipAllowlist = array_values(array_unique($ipAllowlist));
		$this->expiresAt = $expiresAt;
		$this->rateLimitPerMinute = $rateLimitPerMinute;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getUuid(): string
	{
		return $this->uuid;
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

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): self
	{
		$this->description = $description;
		$this->touch();

		return $this;
	}

	public function getOwnerUserId(): int
	{
		return $this->ownerUserId;
	}

	public function getCreatedByUserId(): int
	{
		return $this->createdByUserId;
	}

	public function getChannel(): string
	{
		return $this->channel;
	}

	public function setChannel(string $channel): self
	{
		if (!in_array($channel, [self::CHANNEL_API, self::CHANNEL_MCP, self::CHANNEL_BOTH], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid API connection channel "%s".', $channel));
		}
		$this->channel = $channel;
		$this->touch();

		return $this;
	}

	public function getTokenPrefix(): string
	{
		return $this->tokenPrefix;
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function rotateToken(string $newPrefix, string $newHash): self
	{
		$this->tokenPrefix = $newPrefix;
		$this->tokenHash = $newHash;
		$this->revokedAt = null;
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getAbilities(): array
	{
		return $this->abilities;
	}

	/** @param list<string> $abilities */
	public function setAbilities(array $abilities): self
	{
		$this->abilities = array_values(array_unique($abilities));
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getDeniedAbilities(): array
	{
		return $this->deniedAbilities;
	}

	/** @param list<string> $deniedAbilities */
	public function setDeniedAbilities(array $deniedAbilities): self
	{
		$this->deniedAbilities = array_values(array_unique($deniedAbilities));
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getGrantedSudoAbilities(): array
	{
		return $this->grantedSudoAbilities;
	}

	/** @param list<string> $grantedSudoAbilities */
	public function setGrantedSudoAbilities(array $grantedSudoAbilities): self
	{
		$this->grantedSudoAbilities = array_values(array_unique($grantedSudoAbilities));
		$this->touch();

		return $this;
	}

	public function getSiteScope(): string
	{
		return $this->siteScope;
	}

	/** @return list<int> */
	public function getAllowedSiteIds(): array
	{
		return $this->allowedSiteIds;
	}

	/** @param list<int> $allowedSiteIds */
	public function setSiteRestriction(string $siteScope, array $allowedSiteIds): self
	{
		if (!in_array($siteScope, [self::SITE_SCOPE_ALL, self::SITE_SCOPE_SPECIFIC], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid site scope "%s".', $siteScope));
		}
		$this->siteScope = $siteScope;
		$this->allowedSiteIds = array_values(array_unique(array_map('intval', $allowedSiteIds)));
		$this->touch();

		return $this;
	}

	/** @return list<string> */
	public function getIpAllowlist(): array
	{
		return $this->ipAllowlist;
	}

	/** @param list<string> $ipAllowlist */
	public function setIpAllowlist(array $ipAllowlist): self
	{
		$this->ipAllowlist = array_values(array_unique($ipAllowlist));
		$this->touch();

		return $this;
	}

	public function getRateLimitPerMinute(): ?int
	{
		return $this->rateLimitPerMinute;
	}

	public function setRateLimitPerMinute(?int $rateLimitPerMinute): self
	{
		$this->rateLimitPerMinute = $rateLimitPerMinute;
		$this->touch();

		return $this;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): self
	{
		$this->expiresAt = $expiresAt;
		$this->touch();

		return $this;
	}

	public function getLastUsedAt(): ?\DateTimeImmutable
	{
		return $this->lastUsedAt;
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function isActive(?\DateTimeImmutable $now = null): bool
	{
		if (null !== $this->revokedAt) {
			return false;
		}
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return null === $this->expiresAt || $this->expiresAt > $now;
	}

	public function isChannelAllowed(bool $isMcpRequest): bool
	{
		if (self::CHANNEL_BOTH === $this->channel) {
			return true;
		}

		return $isMcpRequest ? self::CHANNEL_MCP === $this->channel : self::CHANNEL_API === $this->channel;
	}

	public function isSiteAllowed(?int $siteId): bool
	{
		if (self::SITE_SCOPE_ALL === $this->siteScope) {
			return true;
		}
		if (null === $siteId) {
			return false;
		}

		return in_array($siteId, $this->allowedSiteIds, true);
	}

	public function isIpAllowed(?string $clientIp): bool
	{
		if ([] === $this->ipAllowlist) {
			return true;
		}
		if (null === $clientIp || '' === $clientIp) {
			return false;
		}

		return IpUtils::checkIp($clientIp, $this->ipAllowlist);
	}

	public function revoke(): self
	{
		$this->revokedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->touch();

		return $this;
	}

	public function touchLastUsed(): self
	{
		$this->lastUsedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	/** @return array<string, mixed> */
	public function toPublicArray(): array
	{
		return [
			'id' => null !== $this->id ? (int) $this->id : null,
			'uuid' => $this->uuid,
			'name' => $this->name,
			'description' => $this->description,
			'ownerUserId' => $this->ownerUserId,
			'createdByUserId' => $this->createdByUserId,
			'channel' => $this->channel,
			'tokenPrefix' => $this->tokenPrefix,
			'abilities' => $this->abilities,
			'deniedAbilities' => $this->deniedAbilities,
			'grantedSudoAbilities' => $this->grantedSudoAbilities,
			'siteScope' => $this->siteScope,
			'allowedSiteIds' => $this->allowedSiteIds,
			'ipAllowlist' => $this->ipAllowlist,
			'rateLimitPerMinute' => $this->rateLimitPerMinute,
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'lastUsedAt' => $this->lastUsedAt?->format(\DateTimeInterface::ATOM),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
			'active' => $this->isActive(),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
