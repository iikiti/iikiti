<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use iikiti\CMS\Entity\AuditLogEntry;
use iikiti\CMS\Entity\Batch\BatchEvent;
use iikiti\CMS\Entity\Batch\BatchItem;
use iikiti\CMS\Entity\Batch\BatchItemDependency;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\CMS\Entity\Batch\BatchSchedule;
use iikiti\CMS\Entity\Batch\BatchScheduleRun;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Content\ContentReleaseExecution;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use iikiti\CMS\Entity\Content\ContentWorkflowPolicy;
use iikiti\CMS\Entity\Content\WorkflowRecommendationState;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\DigitalAssetUsage;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\DigitalAssetVersion;
use iikiti\CMS\Entity\EntityReference;
use iikiti\CMS\Entity\FirewallIpBan;
use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Notification\NotificationDigestItem;
use iikiti\CMS\Entity\Notification\UserNotificationPreference;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineBinding;
use iikiti\CMS\Entity\Pipeline\PipelineRun;
use iikiti\CMS\Entity\Pipeline\PipelineRunStep;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Entity\Plugin\PluginRecord;
use iikiti\CMS\Entity\ReusableBlockUsage;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Entity\SecretSiteKey;
use iikiti\CMS\Entity\SettingsRevision;
use iikiti\CMS\Entity\SettingsStateMeta;
use iikiti\CMS\Entity\StaticExport\StaticExportBuild;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionSiteAssignment;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowInstanceEvent;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Search\Entity\SearchAnalyzerLayer;
use iikiti\CMS\Search\Entity\SearchConfigGroup;
use iikiti\CMS\Search\Entity\SearchFilter;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Entity\SearchMerchandisingTarget;
use iikiti\CMS\Search\Entity\SearchSynonym;
use iikiti\CMS\Search\Entity\SiteGroup as SearchSiteGroup;

/**
 * Registers all core CMS database tables and views in {@see TableRegistry}.
 */
final class CoreTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			// Core objects & localization
			new TableDefinition(name: 'objects', label: 'Objects', primaryKeyColumns: ['site_id', 'created_date', 'id']),
			new TableDefinition(name: 'object_lookup', label: 'Object Lookup', entityClass: DbObject::class),
			new TableDefinition(name: 'object_identity', label: 'Object Identity', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'object_properties', label: 'Object Properties', entityClass: ObjectProperty::class),
			new TableDefinition(name: 'object_property_locale_index', label: 'Object Property Locale Index', primaryKeyColumns: ['object_property_id', 'site_id', 'query_locale'], auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'object_locale_index_collation', label: 'Object Locale Index Collation', primaryKeyColumns: ['locale_tag'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),

			// Audit & Security
			new TableDefinition(name: 'audit_log_entries', label: 'Audit Log Entries', entityClass: AuditLogEntry::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'roles', label: 'Roles', entityClass: Role::class),
			new TableDefinition(name: 'firewall_ip_bans', label: 'Firewall IP Bans', entityClass: FirewallIpBan::class),
			new TableDefinition(name: 'firewall_visitors', label: 'Firewall Visitors', entityClass: FirewallVisitor::class, auditPolicy: TableAuditPolicy::DISABLED, exportPolicy: TableExportPolicy::EXCLUDED),
			new TableDefinition(name: 'secret_site_keys', label: 'Secret Site Keys', primaryKeyColumns: ['scope_key'], autoIncrementPrimaryKey: false, entityClass: SecretSiteKey::class, auditPolicy: TableAuditPolicy::DISABLED),

			// Plugins & Messenger
			new TableDefinition(name: 'plugin_registry', label: 'Plugin Registry', entityClass: PluginRecord::class),
			new TableDefinition(name: 'external_plugin_sources', label: 'External Plugin Sources', entityClass: ExternalPluginSource::class, exportPolicy: TableExportPolicy::EXCLUDED),
			new TableDefinition(name: 'messenger_messages', label: 'Messenger Messages', auditPolicy: TableAuditPolicy::DISABLED, autoQualifySchema: false),

			// Notifications
			new TableDefinition(
				name: 'notifications',
				label: 'In-App Notifications',
				entityClass: Notification::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'body', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'payload', type: 'json', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'user_notification_preferences',
				label: 'User Notification Preferences',
				entityClass: UserNotificationPreference::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				],
			),
			new TableDefinition(
				name: 'notification_digest_items',
				label: 'Notification Digest Items',
				entityClass: NotificationDigestItem::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				],
			),

			// Digital Asset Manager (DAM)
			new TableDefinition(name: 'digital_asset_site_grants', label: 'Digital Asset Site Grants', primaryKeyColumns: ['asset_id', 'site_id'], autoIncrementPrimaryKey: false),
			new TableDefinition(name: 'digital_asset_folder_site_grants', label: 'Digital Asset Folder Site Grants', primaryKeyColumns: ['folder_id', 'site_id'], autoIncrementPrimaryKey: false),
			new TableDefinition(name: 'digital_asset_collection_items', label: 'Digital Asset Collection Items', primaryKeyColumns: ['collection_id', 'asset_id'], autoIncrementPrimaryKey: false),
			new TableDefinition(name: 'digital_asset_tags', label: 'Digital Asset Tags', primaryKeyColumns: ['asset_id', 'tag_id'], autoIncrementPrimaryKey: false),
			new TableDefinition(name: 'digital_asset_variants', label: 'Digital Asset Variants', entityClass: DigitalAssetVariant::class),
			new TableDefinition(name: 'digital_asset_versions', label: 'Digital Asset Versions', entityClass: DigitalAssetVersion::class),
			new TableDefinition(name: 'digital_asset_usages', label: 'Digital Asset Usages', entityClass: DigitalAssetUsage::class, auditPolicy: TableAuditPolicy::DISABLED),

			// Content, Revisions, Pages, Taxonomies & Editor
			new TableDefinition(name: 'content_revisions', label: 'Content Revisions', primaryKeyColumns: ['site_id', 'created_date', 'id'], entityClass: ContentRevision::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'content_revision_heads', label: 'Content Revision Heads', primaryKeyColumns: ['target_type', 'target_id'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'content_workflow_policies', label: 'Content Workflow Policies', entityClass: ContentWorkflowPolicy::class),
			new TableDefinition(name: 'content_publishing_states', label: 'Content Publishing States', entityClass: ContentPublishingState::class),
			new TableDefinition(
				name: 'content_preview_links',
				label: 'Content Preview Links',
				entityClass: ContentPreviewLink::class,
				columns: [
					new TableColumnDefinition(name: 'token_id', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'state_salt', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'static_export_builds',
				label: 'Static Export Builds',
				entityClass: StaticExportBuild::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'target_id', type: 'bigint'),
					new TableColumnDefinition(name: 'error_summary', type: 'text', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'content_release_items',
				label: 'Content Release Items',
				entityClass: ContentReleaseItem::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
			),
			new TableDefinition(
				name: 'content_release_executions',
				label: 'Content Release Executions',
				entityClass: ContentReleaseExecution::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(
				name: 'content_release_preview_links',
				label: 'Content Release Preview Links',
				entityClass: ContentReleasePreviewLink::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				columns: [
					new TableColumnDefinition(name: 'token_id', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'state_salt', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(name: 'reusable_block_usages', label: 'Reusable Block Usages', entityClass: ReusableBlockUsage::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'entity_references', label: 'Entity References', entityClass: EntityReference::class, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'page_route_paths', label: 'Page Route Paths', primaryKeyColumns: ['site_id', 'path'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'taxonomy_slug_registry', label: 'Taxonomy Slug Registry', primaryKeyColumns: ['site_id', 'slug'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'taxonomy_term_slug_registry', label: 'Taxonomy Term Slug Registry', primaryKeyColumns: ['taxonomy_id', 'slug'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'object_taxonomy_terms', label: 'Object Taxonomy Terms', primaryKeyColumns: ['object_id', 'term_id'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'content_type_slug_registry', label: 'Content Type Slug Registry', primaryKeyColumns: ['slug'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'content_type_schema_migrations', label: 'Content Type Schema Migrations', exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(
				name: 'content_type_schema_migration_values',
				label: 'Content Type Schema Migration Values',
				columns: [
					new TableColumnDefinition(name: 'old_value', type: 'json', sensitive: true),
					new TableColumnDefinition(name: 'new_value', type: 'json', sensitive: true),
				],
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
			),
			new TableDefinition(name: 'custom_content_route_paths', label: 'Custom Content Route Paths', primaryKeyColumns: ['site_id', 'path'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'navigation_menu_slug_registry', label: 'Navigation Menu Slug Registry', primaryKeyColumns: ['site_id', 'slug'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'navigation_menu_location_registry', label: 'Navigation Menu Location Registry', primaryKeyColumns: ['site_id', 'location'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'editor_locks', label: 'Editor Locks', primaryKeyColumns: ['lock_key'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'impersonation_sessions', label: 'Impersonation Sessions', exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED, columns: [new TableColumnDefinition(name: 'session_token_hash', sensitive: true)]),
			new TableDefinition(name: 'settings_state_meta', label: 'Settings State Metadata', primaryKeyColumns: ['scope', 'target_id', 'namespace'], autoIncrementPrimaryKey: false, entityClass: SettingsStateMeta::class, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'settings_revision_heads', label: 'Settings Revision Heads', primaryKeyColumns: ['scope', 'target_id', 'namespace'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'settings_revisions', label: 'Settings Revisions', entityClass: SettingsRevision::class, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),

			// Intranet groups & section access control
			new TableDefinition(name: 'user_group_memberships', label: 'User Group Memberships', primaryKeyColumns: ['group_id', 'user_id', 'source_key'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'section_access_rules', label: 'Section Access Rules', primaryKeyColumns: ['object_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'section_access_rule_groups', label: 'Section Access Rule Groups', primaryKeyColumns: ['object_id', 'group_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'section_effective_access', label: 'Section Effective Access', primaryKeyColumns: ['object_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'section_effective_access_groups', label: 'Section Effective Access Groups', primaryKeyColumns: ['object_id', 'group_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),

			// Workflows
			new TableDefinition(name: 'workflow_definitions', label: 'Workflow Definitions', entityClass: WorkflowDefinition::class),
			new TableDefinition(name: 'workflow_definition_versions', label: 'Workflow Definition Versions', entityClass: WorkflowDefinitionVersion::class),
			new TableDefinition(name: 'workflow_definition_sites', label: 'Workflow Definition Sites', entityClass: WorkflowDefinitionSiteAssignment::class),
			new TableDefinition(name: 'workflow_instances', label: 'Workflow Instances', entityClass: WorkflowInstance::class),
			new TableDefinition(name: 'workflow_instance_events', label: 'Workflow Instance Events', entityClass: WorkflowInstanceEvent::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'workflow_tasks', label: 'Workflow Tasks', entityClass: WorkflowTask::class),
			new TableDefinition(name: 'workflow_recommendation_states', label: 'Workflow Recommendation States', entityClass: WorkflowRecommendationState::class),

			// Batch & Maintenance
			new TableDefinition(name: 'batch_jobs', label: 'Batch Jobs', entityClass: BatchJob::class),
			new TableDefinition(name: 'batch_items', label: 'Batch Items', entityClass: BatchItem::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'batch_item_dependencies', label: 'Batch Item Dependencies', entityClass: BatchItemDependency::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'batch_item_dependency_refs', label: 'Batch Item Dependency Refs', primaryKeyColumns: ['batch_job_id', 'item_key'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'batch_events', label: 'Batch Events', entityClass: BatchEvent::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'batch_schedules', label: 'Batch Schedules', entityClass: BatchSchedule::class),
			new TableDefinition(name: 'batch_schedule_runs', label: 'Batch Schedule Runs', entityClass: BatchScheduleRun::class, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'maintenance_runner_state', label: 'Maintenance Runner State', auditPolicy: TableAuditPolicy::DISABLED),

			// Site Transfer
			new TableDefinition(name: 'site_transfer_identity', label: 'Site Transfer Identity', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'site_transfer_object_map', label: 'Site Transfer Object Map', primaryKeyColumns: ['source_instance_id', 'source_site_id', 'source_object_type', 'source_object_id', 'destination_site_id'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'site_transfer_table_row_map', label: 'Site Transfer Table Row Map', primaryKeyColumns: ['source_instance_id', 'source_site_id', 'table_name', 'source_row_key', 'destination_site_id'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'site_transfer_credentials', label: 'Site Transfer Credentials', primaryKeyColumns: ['batch_job_id'], autoIncrementPrimaryKey: false, auditPolicy: TableAuditPolicy::DISABLED),

			// Search configuration
			new TableDefinition(name: 'search_indexes', label: 'Search Indexes', entityClass: SearchIndex::class),
			new TableDefinition(name: 'search_index_fields', label: 'Search Index Fields', entityClass: SearchIndexField::class),
			new TableDefinition(name: 'search_filters', label: 'Search Filters', entityClass: SearchFilter::class),
			new TableDefinition(name: 'search_analyzer_layers', label: 'Search Analyzer Layers', entityClass: SearchAnalyzerLayer::class),
			new TableDefinition(name: 'search_config_groups', label: 'Search Config Groups', entityClass: SearchConfigGroup::class),
			new TableDefinition(name: 'search_site_groups', label: 'Search Site Groups', entityClass: SearchSiteGroup::class),
			new TableDefinition(name: 'search_synonyms', label: 'Search Synonyms', entityClass: SearchSynonym::class, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id'),
			new TableDefinition(name: 'search_merchandising_rules', label: 'Search Merchandising Rules', entityClass: SearchMerchandisingRule::class, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id'),
			new TableDefinition(name: 'search_merchandising_targets', label: 'Search Merchandising Targets', entityClass: SearchMerchandisingTarget::class, exportPolicy: TableExportPolicy::EXCLUDED),

			// Connected Accounts & Global Outbound Registry
			new TableDefinition(name: 'connected_account_site_links', label: 'Connected Account Site Links', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'connected_account_usages', label: 'Connected Account Usages', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'connected_account_sync_states', label: 'Connected Account Sync States', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'outbound_channel_registrations', label: 'Outbound Channel Registrations', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'outbound_channel_assignments', label: 'Outbound Channel Assignments', auditPolicy: TableAuditPolicy::DISABLED),

			// Pipelines
			new TableDefinition(name: 'pipelines', label: 'Pipelines', entityClass: Pipeline::class, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id'),
			new TableDefinition(name: 'pipeline_versions', label: 'Pipeline Versions', entityClass: PipelineVersion::class, exportPolicy: TableExportPolicy::EXCLUDED),
			new TableDefinition(name: 'pipeline_trigger_index', label: 'Pipeline Trigger Index', primaryKeyColumns: ['site_id', 'trigger_key', 'pipeline_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'pipeline_bindings', label: 'Pipeline Bindings', entityClass: PipelineBinding::class, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id'),
			new TableDefinition(
				name: 'pipeline_runs',
				label: 'Pipeline Runs',
				entityClass: PipelineRun::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'trigger_payload_summary', type: 'json', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'pipeline_run_steps',
				label: 'Pipeline Run Steps',
				entityClass: PipelineRunStep::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'input_summary_json', type: 'json', sensitive: true),
					new TableColumnDefinition(name: 'output_summary_json', type: 'json', sensitive: true),
				],
			),

			// Transfer & GitOps
			new TableDefinition(name: 'config_sync_state', label: 'Config Sync State', exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),

			// Distributed Control Plane & Remote Site Runtimes
			new TableDefinition(name: 'cp_site_runtimes', label: 'Control Plane Site Runtimes', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id'),
			new TableDefinition(
				name: 'cp_site_database_configs',
				label: 'Control Plane Site Database Configs',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'password_encrypted', type: 'text', sensitive: true),
					new TableColumnDefinition(name: 'password_key_id', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'api_connections',
				label: 'API and MCP Connections',
				exportPolicy: TableExportPolicy::EXCLUDED,
				columns: [
					new TableColumnDefinition(name: 'token_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'oauth_clients',
				label: 'OAuth 2.1 Clients',
				exportPolicy: TableExportPolicy::EXCLUDED,
				columns: [
					new TableColumnDefinition(name: 'client_secret_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'oauth_authorization_codes',
				label: 'OAuth 2.1 Authorization Codes',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'code_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'oauth_refresh_tokens',
				label: 'OAuth 2.1 Refresh Tokens',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'token_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'cp_enrollment_tokens',
				label: 'Control Plane Enrollment Tokens',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'site_id', type: 'bigint'),
					new TableColumnDefinition(name: 'token_hash', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'cp_runtime_commands',
				label: 'Control Plane Runtime Commands',
				primaryKeyColumns: ['id'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'payload_json', type: 'json', sensitive: true),
				],
			),
			new TableDefinition(name: 'cp_site_plugin_policies', label: 'Control Plane Site Plugin Policies', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id'),
			new TableDefinition(
				name: 'cp_sso_handoff_codes',
				label: 'Control Plane SSO Handoff Codes',
				primaryKeyColumns: ['code_hash'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'code_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'state_hash', type: 'string', sensitive: true),
					new TableColumnDefinition(name: 'user_email', type: 'string', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'runtime_control_plane_link',
				label: 'Runtime Control Plane Link',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'runtime_private_keys_sealed', type: 'text', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'runtime_projected_settings',
				label: 'Runtime Projected Settings',
				primaryKeyColumns: ['namespace'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition(name: 'sealed_secrets_json', type: 'json', sensitive: true),
				],
			),
			new TableDefinition(name: 'runtime_command_receipts', label: 'Runtime Command Receipts', primaryKeyColumns: ['command_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'runtime_request_nonces', label: 'Runtime Request Nonces', primaryKeyColumns: ['nonce_hash'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'runtime_sso_nonces', label: 'Runtime SSO Nonces', primaryKeyColumns: ['jti_hash'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
		];
	}
}
