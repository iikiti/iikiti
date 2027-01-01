<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\AuditLogEntryRepository;

/**
 * Audit log entry entity.
 *
 * Records all administrative and system actions for audit purposes. Each entry
 * captures who performed the action, what was done, what was affected, and
 * additional context. In debug mode, extended context is captured.
 */
#[ORM\Entity(repositoryClass: AuditLogEntryRepository::class)]
#[ORM\Table(name: 'audit_log_entries')]
#[ORM\Index(name: 'idx_audit_object', columns: ['object_type', 'object_id'])]
#[ORM\Index(name: 'idx_audit_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_audit_created', columns: ['created_at'])]
class AuditLogEntry
{
	/** @var list<string> */
	public const ACTIONS = [
		'created',
		'updated',
		'deleted',
		'assigned_role',
		'removed_role',
		'joined_group',
		'left_group',
		'enabled_plugin',
		'disabled_plugin',
		'installed_plugin',
		'removed_plugin',
		'plugin_packages_synced',
		'plugin_migrations_executed',
		'plugin_migrations_reverted',
		'plugin_rollback',
		'external_plugin_installed',
		'external_plugin_updated',
		'external_plugin_source_updated',
		'external_plugin_update_checked',
		'updated_configuration',
		'audit_purged',
		'logged_in',
		'logged_out',
		'created_api_token',
		'deleted_api_token',
		'property_deleted',
		'firewall_blocked',
		'firewall_throttled',
		'firewall_ip_rule_created',
		'firewall_ip_rule_updated',
		'firewall_ip_rule_deleted',
		'firewall_ip_rules_imported',
		'firewall_ip_banned',
		'firewall_ip_unbanned',
		'firewall_policy_updated',
		'firewall_automation_created',
		'firewall_automation_updated',
		'firewall_automation_deleted',
		'audit_exported',
		'data_exported',
		'schema_migrated',
		'schema_migration_failed',
		'schema_migration_cancelled',
		'schema_restored',
		'schema_unlocked',
		'notification_prefs_updated',
		'notification_digest_sent',
		'notifications_pruned',
		'intranet_config_updated',
		'section_access_updated',
		'break_glass_login',
		'published',
		'unpublished',
		'archived',
		'bulk_content_operation',
		'lock_takeover',
		'identity_link',
		'config_apply',
		'config_delete',
		'config_export',
		'backup_create',
		'backup_restore',
		'backup_verify',
		'site_extract',
		'site_adopt',
		'reusable_block_published',
		'reusable_block_unpublished',
		'connected_account_created',
		'connected_account_oauth',
		'connected_account_site_linked',
		'connected_account_deleted',
		'connected_account_synced',
		'edge_cache_settings_updated',
		'edge_cache_purged',
		'delivery_token_created',
		'delivery_token_revoked',
		'delivery_settings_updated',
		'static_export_target_created',
		'static_export_target_updated',
		'static_export_target_deleted',
		'static_export_triggered',
		'login_failed',
		'mfa_challenge_succeeded',
		'mfa_challenge_failed',
		'mfa_backup_code_used',
		'sudo_escalated',
		'secret_keys_rotated',
		'application_keys_rotated',
		'firewall_rule_pack_activated',
		'firewall_auto_banned',
		'site_export_created',
		'site_export_downloaded',
		'site_import_started',
		'site_import_creds_refreshed',
		'site_created_from_blueprint',
		'site_created',
		'site_updated',
		'site_status_changed',
		'site_deleted',
		'site_database_configured',
		'site_provisioned',
		'api_connection_created',
		'api_connection_updated',
		'api_connection_rotated',
		'api_connection_revoked',
		'oauth_client_created',
		'oauth_token_issued',
		'oauth_token_revoked',
		'batch_job_cancelled',
		'batch_job_retried',
		'search_index_rebuilt',
		'search_index_dropped',
		'search_synonym_created',
		'search_synonym_updated',
		'search_synonym_deleted',
		'search_merch_rule_created',
		'search_merch_rule_updated',
		'search_merch_rule_deleted',
		'outbound_registry_synced',
		'mcp_tool_executed',
		'settings_updated',
		'settings_revision_checkpoint',
		'settings_revision_restored',
		'settings_revisions_pruned',
		'settings_lock_takeover',
		'settings_editing_mode_updated',
		'release_created',
		'release_updated',
		'release_published',
		'release_rolled_back',
		'release_preview_created',
		'release_preview_revoked',
		'user_deactivated',
		'user_reactivated',
		'user_sessions_revoked',
		'maintenance_mode_updated',
		'dlq_message_retried',
		'dlq_message_discarded',
		'partitions_ensured',
		'references_rebuilt',
		'impact_override_confirmed',
		'impersonation_started',
		'impersonation_ended',
		'impersonation_revoked',
		'digital_asset_edit_saved',
		'digital_asset_edit_deleted',
		'digital_asset_derived_created',
		'digital_asset_phash_backfill',
	];

	/** @var list<string> */
	public const ACTOR_TYPES = ['user', 'system'];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: User::class)]
	#[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true)]
	private ?User $user = null;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, options: ['unsigned' => true], nullable: true)]
	private int|string|null $userId = null;

	#[ORM\Column(name: 'actor_type', type: Types::STRING, length: 32)]
	private string $actorType = 'user';

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $action;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 128)]
	private string $objectType;

	#[ORM\Column(name: 'object_id', type: Types::BIGINT, options: ['unsigned' => true], nullable: true)]
	private int|string|null $objectId = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $siteId = null;

	/** @var array<string,mixed>|null */
	#[ORM\Column(name: 'before_state', type: Types::JSON, nullable: true)]
	private ?array $beforeState = null;

	/** @var array<string,mixed>|null */
	#[ORM\Column(name: 'after_state', type: Types::JSON, nullable: true)]
	private ?array $afterState = null;

	/** @var array<string,mixed> */
	#[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
	private array $context = [];

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'ip_address', type: Types::STRING, length: 45, nullable: true)]
	private ?string $ipAddress = null;

	#[ORM\Column(name: 'user_agent', type: Types::TEXT, nullable: true)]
	private ?string $userAgent = null;

	#[ORM\Column(name: 'request_uri', type: Types::TEXT, nullable: true)]
	private ?string $requestUri = null;

	/** Human-readable one-line description; top-level events only. */
	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $summary = null;

	/** Username captured at log time so the initiator stays identifiable after deletion. */
	#[ORM\Column(name: 'username_snapshot', type: Types::STRING, length: 180, nullable: true)]
	private ?string $usernameSnapshot = null;

	/** Parent event for technical sub-events; null for top-level events. */
	#[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'subEvents')]
	#[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
	private ?self $parent = null;

	/** @var Collection<int,AuditLogEntry> */
	#[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
	#[ORM\OrderBy(['id' => \SortDirection::Ascending])]
	private Collection $subEvents;

	public function __construct()
	{
		$this->createdAt = new \DateTimeImmutable();
		$this->subEvents = new ArrayCollection();
	}

	public function getSummary(): ?string
	{
		return $this->summary;
	}

	public function getSiteId(): ?int
	{
		return null !== $this->siteId ? (int) $this->siteId : null;
	}

	public function setSiteId(?int $siteId): static
	{
		$this->siteId = $siteId;

		return $this;
	}

	public function setSummary(?string $summary): static
	{
		$this->summary = $summary;

		return $this;
	}

	public function getUsernameSnapshot(): ?string
	{
		return $this->usernameSnapshot;
	}

	public function setUsernameSnapshot(?string $usernameSnapshot): static
	{
		$this->usernameSnapshot = $usernameSnapshot;

		return $this;
	}

	public function getParent(): ?self
	{
		return $this->parent;
	}

	public function setParent(?self $parent): static
	{
		$this->parent = $parent;

		return $this;
	}

	/** @return Collection<int,AuditLogEntry> */
	public function getSubEvents(): Collection
	{
		return $this->subEvents;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getUser(): ?User
	{
		return $this->user;
	}

	public function setUser(?User $user): static
	{
		$this->user = $user;
		$this->userId = $user?->getId();

		return $this;
	}

	public function getUserId(): int|string|null
	{
		return $this->userId;
	}

	public function getActorType(): string
	{
		return $this->actorType;
	}

	public function setActorType(string $actorType): static
	{
		$this->actorType = $actorType;

		return $this;
	}

	public function getAction(): string
	{
		return $this->action;
	}

	public function setAction(string $action): static
	{
		$this->action = $action;

		return $this;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function setObjectType(string $objectType): static
	{
		$this->objectType = $objectType;

		return $this;
	}

	public function getObjectId(): int|string|null
	{
		return $this->objectId;
	}

	public function setObjectId(int|string|null $objectId): static
	{
		$this->objectId = $objectId;

		return $this;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getBeforeState(): ?array
	{
		return $this->beforeState;
	}

	/**
	 * @param array<string,mixed>|null $beforeState
	 */
	public function setBeforeState(?array $beforeState): static
	{
		$this->beforeState = $beforeState;

		return $this;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getAfterState(): ?array
	{
		return $this->afterState;
	}

	/**
	 * @param array<string,mixed>|null $afterState
	 */
	public function setAfterState(?array $afterState): static
	{
		$this->afterState = $afterState;

		return $this;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getContext(): array
	{
		return $this->context;
	}

	/**
	 * @param array<string,mixed> $context
	 */
	public function setContext(array $context): static
	{
		$this->context = $context;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getIpAddress(): ?string
	{
		return $this->ipAddress;
	}

	public function setIpAddress(?string $ipAddress): static
	{
		$this->ipAddress = $ipAddress;

		return $this;
	}

	public function getUserAgent(): ?string
	{
		return $this->userAgent;
	}

	public function setUserAgent(?string $userAgent): static
	{
		$this->userAgent = $userAgent;

		return $this;
	}

	public function getRequestUri(): ?string
	{
		return $this->requestUri;
	}

	public function setRequestUri(?string $requestUri): static
	{
		$this->requestUri = $requestUri;

		return $this;
	}
}
