<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;

#[ORM\Entity(repositoryClass: SsoProviderRepository::class)]
#[ORM\Table(name: 'sso_providers')]
#[ORM\UniqueConstraint(name: 'uniq_sso_provider_site_slug', columns: ['site_id', 'slug'])]
class SsoProvider
{
	public const string PROTOCOL_OIDC = 'oidc';
	public const string PROTOCOL_SAML = 'saml';

	public const string MFA_BYPASS_NEVER = 'never';
	public const string MFA_BYPASS_WHEN_IDP_ASSERTS = 'when_idp_asserts_mfa';
	public const string MFA_BYPASS_ALWAYS = 'always';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId = 0;

	#[ORM\Column(name: 'slug', type: Types::STRING, length: 64)]
	private string $slug;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'protocol', type: Types::STRING, length: 16)]
	private string $protocol;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $enabled = false;

	#[ORM\Column(name: 'priority', type: Types::INTEGER, options: ['default' => 100])]
	private int $priority = 100;

	#[ORM\Column(name: 'button_label', type: Types::STRING, length: 120, nullable: true)]
	private ?string $buttonLabel = null;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'config', type: Types::JSON, options: ['jsonb' => true])]
	private array $config = [];

	#[ORM\Column(name: 'allow_jit_provisioning', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $allowJitProvisioning = false;

	#[ORM\Column(name: 'allow_email_auto_link', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $allowEmailAutoLink = false;

	#[ORM\Column(name: 'require_verified_email', type: Types::BOOLEAN, options: ['default' => true])]
	private bool $requireVerifiedEmail = true;

	#[ORM\Column(name: 'mfa_bypass_mode', type: Types::STRING, length: 32, options: ['default' => self::MFA_BYPASS_WHEN_IDP_ASSERTS])]
	private string $mfaBypassMode = self::MFA_BYPASS_WHEN_IDP_ASSERTS;

	/** @var list<string> */
	#[ORM\Column(name: 'trusted_idp_mfa_values', type: Types::JSON, options: ['jsonb' => true])]
	private array $trustedIdpMfaValues = [];

	/** @var list<array{idpGroup: string, targetRole: string, scope?: string}> */
	#[ORM\Column(name: 'role_mappings', type: Types::JSON, options: ['jsonb' => true])]
	private array $roleMappings = [];

	/** @var list<string> */
	#[ORM\Column(name: 'default_roles', type: Types::JSON, options: ['jsonb' => true])]
	private array $defaultRoles = [];

	/** @var list<array{idpGroup: string, targetGroupId: int}> */
	#[ORM\Column(name: 'group_mappings', type: Types::JSON, options: ['jsonb' => true])]
	private array $groupMappings = [];

	/** @var list<int> */
	#[ORM\Column(name: 'default_group_ids', type: Types::JSON, options: ['jsonb' => true])]
	private array $defaultGroupIds = [];

	#[ORM\Column(name: 'allow_privileged_role_mapping', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $allowPrivilegedRoleMapping = false;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $slug,
		string $name,
		string $protocol,
		?\DateTimeImmutable $now = null,
	) {
		$this->siteId = max(0, $siteId);
		$this->setSlug($slug);
		$this->name = mb_substr(trim($name), 0, 120);
		$this->setProtocol($protocol);
		$ts = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): void
	{
		$normalized = strtolower(trim($slug));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/D', $normalized)) {
			throw new \InvalidArgumentException('SSO provider slug must be 2-64 lowercase alphanumeric, underscore, or hyphen characters.');
		}
		$this->slug = $normalized;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): void
	{
		$this->name = mb_substr(trim($name), 0, 120);
	}

	public function getProtocol(): string
	{
		return $this->protocol;
	}

	public function setProtocol(string $protocol): void
	{
		if (!\in_array($protocol, [self::PROTOCOL_OIDC, self::PROTOCOL_SAML], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported SSO protocol "%s".', $protocol));
		}
		$this->protocol = $protocol;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): void
	{
		$this->enabled = $enabled;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): void
	{
		$this->priority = $priority;
	}

	public function getButtonLabel(): ?string
	{
		return $this->buttonLabel;
	}

	public function setButtonLabel(?string $buttonLabel): void
	{
		$this->buttonLabel = null !== $buttonLabel && '' !== trim($buttonLabel) ?
			mb_substr(trim($buttonLabel), 0, 120) :
			null;
	}

	/** @return array<string, mixed> */
	public function getConfig(): array
	{
		return $this->config;
	}

	/** @param array<string, mixed> $config */
	public function setConfig(array $config): void
	{
		$this->config = $config;
	}

	public function isAllowJitProvisioning(): bool
	{
		return $this->allowJitProvisioning;
	}

	public function setAllowJitProvisioning(bool $allow): void
	{
		$this->allowJitProvisioning = $allow;
	}

	public function isAllowEmailAutoLink(): bool
	{
		return $this->allowEmailAutoLink;
	}

	public function setAllowEmailAutoLink(bool $allow): void
	{
		$this->allowEmailAutoLink = $allow;
	}

	public function isRequireVerifiedEmail(): bool
	{
		return $this->requireVerifiedEmail;
	}

	public function setRequireVerifiedEmail(bool $require): void
	{
		$this->requireVerifiedEmail = $require;
	}

	public function getMfaBypassMode(): string
	{
		return $this->mfaBypassMode;
	}

	public function setMfaBypassMode(string $mode): void
	{
		if (!\in_array($mode, [self::MFA_BYPASS_NEVER, self::MFA_BYPASS_WHEN_IDP_ASSERTS, self::MFA_BYPASS_ALWAYS], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid MFA bypass mode "%s".', $mode));
		}
		$this->mfaBypassMode = $mode;
	}

	/** @return list<string> */
	public function getTrustedIdpMfaValues(): array
	{
		return $this->trustedIdpMfaValues;
	}

	/** @param list<string> $values */
	public function setTrustedIdpMfaValues(array $values): void
	{
		$this->trustedIdpMfaValues = array_values(array_filter($values, static fn (string $v): bool => '' !== trim($v)));
	}

	/** @return list<array{idpGroup: string, targetRole: string, scope?: string}> */
	public function getRoleMappings(): array
	{
		return $this->roleMappings;
	}

	/** @param list<array{idpGroup: string, targetRole: string, scope?: string}> $mappings */
	public function setRoleMappings(array $mappings): void
	{
		$this->roleMappings = $mappings;
	}

	/** @return list<string> */
	public function getDefaultRoles(): array
	{
		return $this->defaultRoles;
	}

	/** @param list<string> $roles */
	public function setDefaultRoles(array $roles): void
	{
		$this->defaultRoles = array_values(array_filter($roles, static fn (string $r): bool => '' !== trim($r)));
	}

	/** @return list<array{idpGroup: string, targetGroupId: int}> */
	public function getGroupMappings(): array
	{
		return $this->groupMappings;
	}

	/** @param list<array{idpGroup: string, targetGroupId: int}> $mappings */
	public function setGroupMappings(array $mappings): void
	{
		$this->groupMappings = $mappings;
	}

	/** @return list<int> */
	public function getDefaultGroupIds(): array
	{
		return $this->defaultGroupIds;
	}

	/** @param list<int> $groupIds */
	public function setDefaultGroupIds(array $groupIds): void
	{
		$this->defaultGroupIds = array_values(array_unique(array_filter($groupIds, static fn (int $id): bool => $id > 0)));
	}

	public function isAllowPrivilegedRoleMapping(): bool
	{
		return $this->allowPrivilegedRoleMapping;
	}

	public function setAllowPrivilegedRoleMapping(bool $allow): void
	{
		$this->allowPrivilegedRoleMapping = $allow;
	}

	public function touch(?\DateTimeImmutable $now = null): void
	{
		$this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toAdminArray(bool $hasClientSecret = false, bool $hasSpPrivateKey = false): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'slug' => $this->slug,
			'name' => $this->name,
			'protocol' => $this->protocol,
			'enabled' => $this->enabled,
			'priority' => $this->priority,
			'buttonLabel' => $this->buttonLabel,
			'config' => $this->config,
			'allowJitProvisioning' => $this->allowJitProvisioning,
			'allowEmailAutoLink' => $this->allowEmailAutoLink,
			'requireVerifiedEmail' => $this->requireVerifiedEmail,
			'mfaBypassMode' => $this->mfaBypassMode,
			'trustedIdpMfaValues' => $this->trustedIdpMfaValues,
			'roleMappings' => $this->roleMappings,
			'defaultRoles' => $this->defaultRoles,
			'groupMappings' => $this->groupMappings,
			'defaultGroupIds' => $this->defaultGroupIds,
			'allowPrivilegedRoleMapping' => $this->allowPrivilegedRoleMapping,
			'hasClientSecret' => $hasClientSecret,
			'hasSpPrivateKey' => $hasSpPrivateKey,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
