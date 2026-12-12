<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;

#[ORM\Entity(repositoryClass: ScimClientRepository::class)]
#[ORM\Table(name: 'scim_clients')]
#[ORM\UniqueConstraint(name: 'uniq_scim_client_token_hash', columns: ['token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_scim_client_prev_token_hash', columns: ['previous_token_hash'])]
#[ORM\Index(name: 'idx_scim_client_site', columns: ['site_id'])]
#[ORM\Index(name: 'idx_scim_client_sso_provider', columns: ['sso_provider_id'])]
class ScimClient
{
	public const string TOKEN_PREFIX = 'scim1_';
	public const string SSO_LINK_EXTERNAL_ID = 'external_id';
	public const string SSO_LINK_NONE = 'none';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'sso_provider_id', type: Types::BIGINT, nullable: true)]
	private ?int $ssoProviderId = null;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64)]
	private string $tokenHash;

	#[ORM\Column(name: 'token_prefix', type: Types::STRING, length: 24)]
	private string $tokenPrefix;

	#[ORM\Column(name: 'previous_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $previousTokenHash = null;

	#[ORM\Column(name: 'previous_token_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $previousTokenExpiresAt = null;

	#[ORM\Column(name: 'token_last_used_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $tokenLastUsedAt = null;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'allow_user_adoption', type: Types::BOOLEAN)]
	private bool $allowUserAdoption = false;

	#[ORM\Column(name: 'sso_link_mode', type: Types::STRING, length: 32)]
	private string $ssoLinkMode = self::SSO_LINK_NONE;

	/** @var list<string> */
	#[ORM\Column(name: 'default_roles', type: Types::JSON, options: ['jsonb' => true])]
	private array $defaultRoles = [];

	/** @var list<array{scimValue: string, targetRole: string, scope: string, siteId?: int}> */
	#[ORM\Column(name: 'role_mappings', type: Types::JSON, options: ['jsonb' => true])]
	private array $roleMappings = [];

	#[ORM\Column(name: 'allow_privileged_role_mapping', type: Types::BOOLEAN)]
	private bool $allowPrivilegedRoleMapping = false;

	#[ORM\Column(name: 'created_by', type: Types::BIGINT, nullable: true)]
	private ?int $createdBy = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $name,
		string $tokenHash,
		string $tokenPrefix,
		?int $createdBy = null,
		?\DateTimeImmutable $now = null,
	) {
		$ts = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->name = $name;
		$this->tokenHash = $tokenHash;
		$this->tokenPrefix = $tokenPrefix;
		$this->createdBy = $createdBy;
		$this->createdAt = $ts;
		$this->updatedAt = $ts;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function isGlobal(): bool
	{
		return 0 === $this->siteId;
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

	public function getSsoProviderId(): ?int
	{
		return $this->ssoProviderId;
	}

	public function setSsoProviderId(?int $ssoProviderId): void
	{
		$this->ssoProviderId = $ssoProviderId;
		$this->touch();
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function getTokenPrefix(): string
	{
		return $this->tokenPrefix;
	}

	public function getPreviousTokenHash(): ?string
	{
		return $this->previousTokenHash;
	}

	public function getPreviousTokenExpiresAt(): ?\DateTimeImmutable
	{
		return $this->previousTokenExpiresAt;
	}

	public function rotateToken(string $newHash, string $newPrefix, bool $revokePrevious = false, int $graceSeconds = 86400): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if ($revokePrevious) {
			$this->previousTokenHash = null;
			$this->previousTokenExpiresAt = null;
		} else {
			$this->previousTokenHash = $this->tokenHash;
			$this->previousTokenExpiresAt = $now->modify(sprintf('+%d seconds', min(604800, max(60, $graceSeconds))));
		}
		$this->tokenHash = $newHash;
		$this->tokenPrefix = $newPrefix;
		$this->updatedAt = $now;
	}

	public function getTokenLastUsedAt(): ?\DateTimeImmutable
	{
		return $this->tokenLastUsedAt;
	}

	public function setTokenLastUsedAt(\DateTimeImmutable $at): void
	{
		$this->tokenLastUsedAt = $at;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): void
	{
		$this->enabled = $enabled;
		$this->touch();
	}

	public function isAllowUserAdoption(): bool
	{
		return $this->allowUserAdoption;
	}

	public function setAllowUserAdoption(bool $allow): void
	{
		$this->allowUserAdoption = $allow;
		$this->touch();
	}

	public function getSsoLinkMode(): string
	{
		return $this->ssoLinkMode;
	}

	public function setSsoLinkMode(string $mode): void
	{
		if (!\in_array($mode, [self::SSO_LINK_EXTERNAL_ID, self::SSO_LINK_NONE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid ssoLinkMode "%s".', $mode));
		}
		$this->ssoLinkMode = $mode;
		$this->touch();
	}

	/**
	 * @return list<string>
	 */
	public function getDefaultRoles(): array
	{
		return $this->defaultRoles;
	}

	/**
	 * @param list<string> $roles
	 */
	public function setDefaultRoles(array $roles): void
	{
		$this->defaultRoles = array_values(array_unique($roles));
		$this->touch();
	}

	/**
	 * @return list<array{scimValue: string, targetRole: string, scope: string, siteId?: int}>
	 */
	public function getRoleMappings(): array
	{
		return $this->roleMappings;
	}

	/**
	 * @param list<array{scimValue: string, targetRole: string, scope: string, siteId?: int}> $mappings
	 */
	public function setRoleMappings(array $mappings): void
	{
		$this->roleMappings = array_values($mappings);
		$this->touch();
	}

	public function isAllowPrivilegedRoleMapping(): bool
	{
		return $this->allowPrivilegedRoleMapping;
	}

	public function setAllowPrivilegedRoleMapping(bool $allow): void
	{
		$this->allowPrivilegedRoleMapping = $allow;
		$this->touch();
	}

	public function getCreatedBy(): ?int
	{
		return $this->createdBy;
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
	public function toSummaryArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'name' => $this->name,
			'ssoProviderId' => $this->ssoProviderId,
			'tokenPrefix' => $this->tokenPrefix,
			'previousTokenExpiresAt' => $this->previousTokenExpiresAt?->format(\DateTimeInterface::ATOM),
			'tokenLastUsedAt' => $this->tokenLastUsedAt?->format(\DateTimeInterface::ATOM),
			'enabled' => $this->enabled,
			'allowUserAdoption' => $this->allowUserAdoption,
			'ssoLinkMode' => $this->ssoLinkMode,
			'defaultRoles' => $this->defaultRoles,
			'roleMappings' => $this->roleMappings,
			'allowPrivilegedRoleMapping' => $this->allowPrivilegedRoleMapping,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
