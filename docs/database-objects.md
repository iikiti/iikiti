# Database objects and entity conventions

## Core object model

`iikiti\CMS\Entity\DbObject` is the mapped root for records that represent CMS objects. It uses single-table inheritance: concrete subclasses share the physical `objects` table and are distinguished by the `type` discriminator. The dynamic discriminator listener registers each concrete subclass using its lowercase short class name. Doctrine maps the entity to the updatable `object_lookup` view so ID-only ORM reads can first use the global identity index and then prune the physical partitions.

A DbObject provides the shared object id, creation date, site id, creator id, and property collection. Object properties remain stored separately in `object_properties` and are managed through `PropertiedTrait`.

Use `DbObject` for new persistent CMS domain objects unless there is a specific, very good reason not to. A subclass joins the `objects` table; it cannot retain a separate table. Map subtype-only columns as nullable because the shared table stores multiple concrete object types. Give subtype fields distinct column names when another subtype uses the same PHP property name.

Entity repositories for DbObject subclasses should extend `iikiti\CMS\Repository\ObjectRepository`. It provides site filtering, property queries, and the shared query/cache behavior. Repository implementations should preserve those defaults unless their object semantics specifically require a documented override.

## Site ids and global objects

`objects.site_id` is a scalar unsigned BIGINT, not a relation to a Site row. Site id `0` means global or no site; there is no Site row with id `0`. Database identity sequences start at `1`, and no object row should be assigned id `0`.

Use `getSiteId()` and `setSiteId()` for the scalar site value. `setSite(Site)` is a convenience method for assigning an already-persisted site. `SITE_SPECIFIC = true` objects are filtered to the current site by `ObjectRepository`; `SITE_SPECIFIC = false` objects use site id `0`. A repository may disable that default filter when an endpoint intentionally searches across all site ids, and the override should be explicit.

## Adding a DbObject subtype

1. Create a concrete `#[ORM\Entity]` subclass of `DbObject` and assign it an entity-specific repository extending `ObjectRepository`.
2. Choose whether it is site-specific. Set the `SITE_SPECIFIC` class constant to `false` for global objects and persist them with `site_id = 0`.
3. Map subtype-only fields to nullable columns in `objects`; avoid column-name collisions across siblings. Whenever a migration adds or removes columns on `objects`, use `iikiti\CMS\Doctrine\ObjectLookupViewBuilder` (`fetchObjectColumns()` + `buildRefreshSql()`) to drop and recreate the `object_lookup` view and its `INSTEAD OF` insert/update/delete triggers so ORM reads and writes expose the new columns. Plugin `DbObject` subclasses must also annotate `#[DbObjectDiscriminator('type')]` (or implement `DbObjectSubtypeProviderInterface`); unmapped rows fall back to read-only generated `UnknownDbObject` proxies (see [`plugin-development.md#defining-custom-dbobject-subtypes`](plugin-development.md#defining-custom-dbobject-subtypes) and [`core-vs-plugins.md`](core-vs-plugins.md)).
4. Put global uniqueness on the object identity registry and add physical indexes to the partitioned `objects` root in a schema migration. Do not add global unique indexes to the partitioned table unless the partition columns are part of the key.
5. Add the discriminator/data migration, repository tests, and update this exception list if an entity or repository must remain standalone.

`ApiToken`, `IconSetEntity`, `IconEntity`, `DigitalAssetFolder`, `DigitalAssetCollection`, and `DigitalAssetTag` are DbObject subtypes. API tokens are global objects with site id `0`, while `creator_id`, `api_token_user_id`, and `api_token_auth_proofs` (nullable JSON storing RFC 8176 authentication proof timestamps for stateless `/api/*` sudo checks) track token ownership and session assurance. Icon sets and icons are global objects; icons reference their set through `icon_set_id`. DAM organization entities (`DigitalAssetFolder`, `DigitalAssetCollection`, `DigitalAssetTag`) are also global `DbObject` subtypes (`SITE_SPECIFIC = false`, `site_id = 0`) storing nullable STI columns on `objects` (with many-to-many join tables `digital_asset_folder_site_grants`, `digital_asset_collection_items`, and `digital_asset_tags`).

## Partitioned object storage and localization

The physical `objects` table uses top-level `LIST (site_id)` partitions and
calendar-quarter `RANGE (created_date)` subpartitions, so each site has four date
partitions per year. Site id `0` is the global/no-site partition. The
`iikiti:objects:ensure-partitions` command and the Doctrine pre-persist/update
listener create missing site/quarter partitions, including quarters needed by
historical site-transfer imports.

PostgreSQL cannot enforce a global `PRIMARY KEY (id)` or a simple inbound
foreign key on a table partitioned by both `site_id` and `created_date`.
`object_identity` therefore owns the globally unique ID, the partition key, and
the values whose uniqueness spans partitions (`token`, `slug`, asset public
token, and icon-set/name). `objects` has a composite physical key containing
`site_id`, `created_date`, and `id`; a composite cascading foreign key keeps it
paired with the registry. Existing object references target
`object_identity.id`. Deferred integrity triggers prevent identity/partition
rows from becoming orphaned or diverging.

`object_lookup` is a view over the identity registry and partitioned table with
insert/update/delete triggers. All `DbObject` Doctrine mappings use this view,
preserving the public single-ID API, ORM `find()`, lazy associations, and
generated IDs. Direct writes to `objects` or `object_identity` bypass that
contract and are unsupported; use the ORM or the partition/identity services.
When a schema migration adds or removes nullable STI columns on `objects`, call
`iikiti\CMS\Doctrine\ObjectLookupViewBuilder::buildRefreshSql()` so the view
projection and `iikiti_object_lookup_{insert,update,delete}` trigger functions
stay synchronized with the physical table columns.
The standard Doctrine schema tool cannot manage this view/partition/trigger
layout. The migrations are authoritative for these relations. The partition
cutover migration is intentionally irreversible; rollback requires restoring
the pre-migration database backup.

The cutover checks `object_properties.object_id` before adding its
identity-registry foreign key. If legacy orphan property rows exist, it preserves
them and adds the FK as `NOT VALID` so new writes are still checked. Review and
repair those rows separately, then validate the constraint with
`ALTER TABLE <schema>.object_properties VALIDATE CONSTRAINT fk_object_properties_identity`.

Localized property JSON remains in `object_properties.value`. Its indexed query
projection and ICU collation registry (`object_property_locale_index` and
`object_locale_index_collation`) are DBAL-managed infrastructure tables rather
than CMS domain entities. Rebuild projections/collations after plugin locale
declarations or supported-locale changes with
`iikiti:locale-index:rebuild`. See [`localization.md`](localization.md) for the
BCP 47 value contract and locale-resolution rules.

## Justified standalone entities and repositories

Standalone entities and their repositories must have a concrete reason to avoid the DbObject hierarchy. Keep this list current when adding exceptions.

| Entity or group | Why it remains standalone |
| --- | --- |
| `ObjectProperty` / `ObjectPropertyRepository` | The property side-table for every DbObject. Making each property a DbObject would create a circular, unbounded object/property model. |
| `AuditLogEntry` / `AuditLogEntryRepository` | Append-only audit history with user snapshots and nested events. Putting audit events in the audited object table would make the audit store recursive and couple its retention lifecycle to CMS content. |
| `Role` / `RoleRepository` | Global security configuration synchronized with the runtime authorization system, not user/site-owned CMS content. |
| `PluginRecord` / `PluginRecordRepository` | Plugin installation bookkeeping has system-level rows and custom nullable VARCHAR `site_id` semantics. |
| `DigitalAssetVariant` | A rendition/variant child row owned by a digital asset object, rather than an independently addressable CMS object. |
| `DigitalAssetVersion` / `DigitalAssetVersionRepository` (`digital_asset_versions`) | Immutable binary version-history child rows owned by an uploaded digital asset (`asset_id` cascading FK with unique `(asset_id, version_number)`). Stores historical storage keys, checksums, dimensions, and change notes for replace-in-place and rollback rather than independently addressable CMS objects. |
| `DigitalAssetUsage` / `DigitalAssetUsageRepository` (`digital_asset_usages`) | Derived inverted "Where Used" reference index mapping `(asset_id, context_type, context_id, field_path, is_draft)` across pages, templates, sites, applications, and plugin payloads. Rewritten on every content save and fully rebuildable via `iikiti:asset:usage:rebuild`, so it is operational index metadata rather than user-authored CMS content. |
| `WorkflowDefinition`, `WorkflowDefinitionVersion`, `WorkflowDefinitionSiteAssignment`, `WorkflowInstance`, `WorkflowInstanceEvent`, `WorkflowTask` and their workflow repositories | A specialized workflow runtime with versioned graphs, nullable site/subject ownership, plugin/system owners, and association/history rows. Its lifecycle and optional ownership do not fit the required DbObject creator/site columns. `WorkflowDefinitionSiteAssignment` is a join table. |
| `BatchJob`, `BatchItem`, `BatchItemDependency`, `BatchEvent`, `BatchSchedule`, `BatchScheduleRun` | Operational queue, dependency, progress-event and schedule state. These high-volume records need worker claims, retries, and lifecycle independent from editable CMS content; they are not site-owned content objects. |
| `site_transfer_identity`, `site_transfer_object_map`, `site_transfer_table_row_map`, `site_transfer_credentials`, `batch_item_dependency_refs` | Migration-owned DBAL tables for the persistent installation UUID, source-to-destination identity mapping (for both `DbObject`s and registered non-`DbObject` plugin table rows), encrypted short-lived transfer credentials, and bounded dependency staging. They are operational lookup/staging tables, not Doctrine entities. |
| `object_identity`, `object_property_locale_index`, `object_locale_index_collation` | Database-managed object ID/partition-key registry and locale-aware query/index projections. They enforce global identity and support collated indexed access to JSON property values; they are persistence infrastructure, not user-addressable CMS objects. |
| `FirewallIpBan` / `FirewallIpBanRepository` (`firewall_ip_bans`) | Operational, high-volume, short-TTL auto and manual IP/CIDR ban state with strike counters and backoff history. It has its own expiry and purge lifecycle and mirrors into the compiled firewall matcher, so it is not site-owned CMS content. Site `0` denotes a global ban. |
| `SecretSiteKey` / `secret_site_keys` | Standalone ORM key metadata for wrapped per-site and global secrets master keys. It is operational cryptographic material, not user-addressable CMS content; the nullable site relation cascades key deletion with its Site. |
| `SearchIndex`, `SearchIndexField`, `SearchFilter`, `SearchAnalyzerLayer`, `SearchConfigGroup`, `Search\SiteGroup` and their search repositories | Search configuration and its field/filter/analyzer/site-assignment rows form a separate configuration graph with their own tables and lifecycle, not CMS content objects. Several are child or join rows rather than independently addressable objects. |
| `search_embeddings` (in `plugins/iikiti-semantic-search/`) | DBAL-managed `pgvector` sidecar table storing chunked vector embeddings keyed by `(index_slug, object_type, object_id, chunk_index, provider, model, dimensions)` with partial HNSW/halfvec expression indexes. Derived operational search index infrastructure (fully rebuildable via `iikiti:search:embeddings:backfill`), not a `DbObject`. |
| `CspReport` / `CspReportRepository` (`csp_reports`, in `plugins/iikiti-csp-reporting/`) | Write-only Content-Security-Policy violation reports posted unauthenticated by browsers. High-volume telemetry with its own pruning retention (`CspReportPruner`) and nullable `site_id` / structured violation columns, not user-authored CMS content. |
| `ContentRevision` / `ContentRevisionRepository` (`content_revisions`) | Immutable, append-only content snapshot history child rows (`blocks` + `settings`) partitioned by `LIST (site_id)` → quarterly `RANGE (created_date)` like `objects`, with `target_id → object_identity.id ON DELETE CASCADE` and PostgreSQL triggers blocking updates/deletes (except author redaction, site relocation, autosave pruning, and target cascade). Making revisions `DbObject` rows would expose them to mutable EAV properties and trigger cache/search/asset listeners on every snapshot. |
| `content_revision_heads` | Migration-owned non-partitioned allocator table (`PRIMARY KEY (target_type, target_id)`, FK to `object_identity.id ON DELETE CASCADE`) guaranteeing unique per-target `revision_number` across quarterly `content_revisions` partitions. |
| `ContentWorkflowPolicy` / `ContentWorkflowPolicyRepository` (`content_workflow_policies`) | Per-site (`site_id = 0` global fallback) default/allowed workflow mapping for publishable `object_type`s (`*` wildcard fallback) and `allow_editor_selection` flag. Configuration metadata rather than user-authored content. |
| `ContentPublishingState` / `ContentPublishingStateRepository` (`content_publishing_states`) | Operational publishing runtime state per publishable target (`object_id`, `object_type`, `site_id`), tracking `active_workflow_instance_id`, `review_revision_number`, `scheduled_revision_number`, `publish_at`/`unpublish_at` retry backoff counters, and error diagnostics independently of EAV object properties. |
| `ContentPreviewLink` / `ContentPreviewLinkRepository` (`content_preview_links`) | Revocable, short-TTL HMAC preview token metadata (`token_id`, `state_salt`, `mode`, `preview_at`, `expires_at`, `revoked_at`, `max_views`, `access_count`) with high-volume access updates and automated 90-day pruning. |
| `ContentReleaseItem`, `ContentReleaseExecution`, `ContentReleasePreviewLink` (`content_release_items`, `content_release_executions`, `content_release_preview_links`) | Child staging items, atomic execution/rollback ledger, and revocable site-wide preview link tokens owned by a `ContentRelease` `DbObject` (`release_id -> object_identity(id) ON DELETE CASCADE`). Kept standalone to support the PostgreSQL partial unique index enforcing exclusive active-release membership (`uq_cri_active_target`), JSONB staged/rollback snapshots, DBAL lease claiming, and high-volume preview access counts. |
| `WorkflowRecommendationState` / `WorkflowRecommendationStateRepository` (`workflow_recommendation_states`) | Per-site audit/status tracking (`pending`, `applied`, `dismissed`) for plugin-contributed workflow and policy recommendations. |
| `ReusableBlockUsage` / `ReusableBlockUsageRepository` (`reusable_block_usages`) | Derived inverted "Where Used" index mapping `(reusable_block_id, context_type, context_id, is_draft, block_path)` across templates, pages, shells, and nested reusable blocks. Rebuilt on every save and via `iikiti:reusable-blocks:rebuild-usage`; used for cycle detection, usage counts, and delete conflict guards. |
| `page_route_paths` | Migration-owned uniqueness & lookup table (`(site_id, path)` unique, `page_id -> object_identity.id ON DELETE CASCADE`) mapping multi-segment page URLs to `Page` IDs across `objects` partitions. Rebuilt via `iikiti:pages:rebuild-paths`. |
| `taxonomy_slug_registry`, `taxonomy_term_slug_registry`, `object_taxonomy_terms` | Migration-owned uniqueness registries and normalized `(object_id, term_id)` join table for `Taxonomy` and `TaxonomyTerm` across `objects` partitions. |
| `navigation_menu_slug_registry`, `navigation_menu_location_registry` | Migration-owned `(site_id, slug)` and `(site_id, location)` uniqueness registries for `NavigationMenu` across `objects` partitions (`ON DELETE CASCADE` to `object_identity(id)`). |
| `content_type_slug_registry`, `custom_content_route_paths` | Migration-owned global uniqueness registry for `ContentTypeDefinition` (`ct_slug`) and site-unique route lookup table for `CustomContentEntry` (`(site_id, path)`). |
| `editor_locks` | Migration-owned ephemeral operational coordination table (`lock_key PK`, `fencing_token`, `expires_at`) for single-user exclusive block editor locking. Requires atomic PostgreSQL `INSERT ... ON CONFLICT ... WHERE` upserts and monotonic fencing token increments; not a CMS content object. |
| `user_group_memberships` | Normalized `(group_id, user_id, source_key)` join and provenance table linking `User`s to `UserGroup`s (`'manual'` vs `'sso:<provider_id>'`) with cascading FKs to `object_identity(id)`. Enables indexed PostgreSQL Search/DAM SQL joins and non-destructive SSO group reconciliation. Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`). |
| `section_access_rules`, `section_access_rule_groups`, `section_effective_access`, `section_effective_access_groups` | Migration-owned access-control policy and materialized effective-access projection tables for hierarchical `Page` trees and `DigitalAssetFolder` trees. Kept outside partitioned `objects` to support cascading FKs to `UserGroup` IDs, `rule_revision` tracking, and O(1) SQL `EXISTS` filtering in PostgreSQL Search, Sitemap, and DAM delivery; rebuildable via `iikiti:access:rebuild-effective`. Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`). |

These exceptions do not weaken the default: a new entity/repository should use `DbObject`/`ObjectRepository` unless its design warrants an explicit exception here.

Note: `iikiti:objects:ensure-partitions` pre-creates current and next 3 quarterly partitions for both `objects` and `content_revisions`. Moving a `DbObject` to another `site_id` relocates its `content_revisions` rows via PostgreSQL row movement (`RevisionSiteRelocationListener`); call `RevisionSiteRelocator::prepare()` before opening a transaction for planned moves.

### Published-State Projection & Query Filtering

Publishable `DbObject` entities project `is_published`, `publish_state`, `publish_at`, and `unpublish_at` onto `objects` / `object_lookup` (nullable; infrastructure `DbObject` subtypes such as `User`, `Site`, and `ApiToken` leave `is_published = NULL`; `AbstractDigitalAsset` participates in scheduled publishing via `asset_visibility` while also keeping `is_published = NULL` so `PublishedObjectFilter` remains governed by DAM visibility). Public/live routes enable Doctrine's `published_content` SQL filter (`PublishedObjectFilter` via `PublishedContentContext`), while admin/editor/content routes default to `unfiltered`. `ObjectRepository` supports explicit `$options` overrides (`filterByPublished`, `publishedAt`, `publishStates`, `accessibleTo`). See [`editorial-workflows-and-previews.md`](editorial-workflows-and-previews.md).

### Standalone Plugin Entity Exceptions

- `iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal` (`dam_enrichment_proposals`): Transient workflow-scoped AI staging record tied to a `WorkflowInstance` and an `AbstractDigitalAsset`, holding potentially large OCR payloads (up to 500 KB) and queried by `(asset_id, status)` for the optional DAM publish gate; never rendered or searched as a standalone CMS object.
- `iikiti\Extension\Redirects\Entity\RedirectRule` (`redirect_rules`, in `plugins/iikiti-redirects/`): Site-scoped URL redirect registry requiring a unique `(site_id, match_type, source_pattern)` index (not enforceable across partitioned `objects`), atomic `ON CONFLICT` upserts for auto-generated 301s, and raw DBAL `hit_count`/`last_hit_at` updates without firing EAV/search/audit listeners on public hits. Registered with `TableExportPolicy::SITE_SCOPED` for Site Transfer.
- `iikiti\Extension\Redirects\Entity\RedirectNotFoundLog` (`redirect_not_found_logs`, in `plugins/iikiti-redirects/`): Bounded, high-volume public 404 telemetry keyed by unique `(site_id, path_hash)` with hard per-site LRU eviction and scheduled retention pruning (same operational rationale as `csp_reports` and `firewall_ip_bans`). Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`).
- `iikiti\Extension\Webhooks\Entity\WebhookSubscription`, `WebhookDelivery`, `WebhookDeliveryAttempt` (`webhook_subscriptions`, `webhook_deliveries`, `webhook_delivery_attempts`, in `plugins/iikiti-webhooks/`): Site-scoped outbound webhook subscription registry (requiring GIN-indexed `JSONB` `event_types` lookups and atomic DBAL circuit-breaker updates without firing `DbObject` listeners) and high-volume operational delivery/attempt telemetry with crash-safe `claimed_until` leases and scheduled retention pruning. All three tables are excluded from Site Transfer (`TableExportPolicy::EXCLUDED`) so cloned/staging sites never fire production webhooks.
- `iikiti\Extension\MfaWebauthn\Entity\WebauthnCredential` (`webauthn_credentials`, in `plugins/iikiti-mfa-webauthn/`): Cryptographic WebAuthn / FIDO2 public-key credential material owned by a `User` (`user_id -> object_identity.id ON DELETE CASCADE`), requiring globally unique `credential_id_hash`, COSE public keys, and atomic `sign_count` updates with clone detection. Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`).
- `iikiti\Extension\SsoOidc\Entity\SsoProvider`, `SsoUserIdentity`, `SsoReplayAssertion` (`sso_providers`, `sso_user_identities`, `sso_replay_assertions`, in `plugins/iikiti-sso-oidc/`): Per-site/global (`site_id = 0`) IdP configuration registry (`UNIQUE (site_id, slug)`), external-subject identity links with `managed_roles` reconciliation snapshots (`UNIQUE (provider_id, external_subject)`), and single-use SAML `AssertionID` / OIDC `jti` replay protection table. Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`) so staging/cloned sites never inherit production IdP configurations or identities.
- `iikiti\Extension\SsoScim\Entity\ScimClient`, `ScimResource` (`scim_clients`, `scim_resources`, in `plugins/iikiti-sso-scim/`): Per-site/global SCIM 2.0 client credential registry (`UNIQUE (token_hash)`, `UNIQUE (previous_token_hash)`, `sensitive: true` on token hashes) and per-client external-ID resource mapping with partial unique index `(client_id, resource_type, external_id) WHERE external_id IS NOT NULL`, `SELECT ... FOR UPDATE` row locking, and `TableExportPolicy::EXCLUDED` isolation. All FKs to `DbObject`s reference `object_identity(id)`.
- `iikiti\Extension\Telemetry\Entity\TelemetryDailyRollup` (`telemetry_daily_rollups`, in `plugins/iikiti-telemetry/`): High-volume operational daily counter and fixed-bucket latency rollup table (`UNIQUE (bucket_date, metric_key)`) populated via atomic `ON CONFLICT` upserts when opt-in anonymous telemetry is enabled, with 14-day scheduled retention pruning. Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`).
- `iikiti\CMS\Entity\ConnectedAccountSiteLink`, `ConnectedAccountUsage` (`connected_account_site_links`, `connected_account_usages`): Operational join and "Where Used" projection tables for global `ConnectedAccount` `DbObject`s (`SITE_SPECIFIC = false`, `site_id = 0`). Excluded from Site Transfer (`TableExportPolicy::EXCLUDED`).
- `iikiti\Extension\Forms\Entity\FormDefinition`, `FormSubmission` and companion tables (`form_definitions`, `form_site_settings`, `form_notification_rules`, `form_notification_assignments`, `form_webhook_bindings`, `form_integration_rules`, `form_integration_assignments`, `form_submissions`, `form_submission_attachments`, `form_submission_notes`, `form_notification_deliveries`, `form_integration_deliveries`, in `plugins/iikiti-forms/`): Site-scoped form definitions requiring `UNIQUE (site_id, slug)` and high-volume unauthenticated public submissions/PII with retention/anonymization pruning. Config tables use `TableExportPolicy::SITE_SCOPED`; submissions/PII/deliveries/webhook bindings use `TableExportPolicy::EXCLUDED`.
- `captcha_site_configs` (in `plugins/iikiti-captcha/`), `form_analytics_rules` / `form_analytics_assignments` (in `plugins/iikiti-forms-analytics/`), and `form_partial_configs` / `form_partial_submissions` (in `plugins/iikiti-forms-partial/`): Site-scoped plugin configuration and operational partial-capture tables (`TableExportPolicy::SITE_SCOPED` for config rules; `TableExportPolicy::EXCLUDED` for `captcha_site_configs` and `form_partial_submissions`).


### Standalone Plugin Entity Exceptions — Consent Management (`consent-management`)

The following 8 tables in `plugins/consent-management/src/Entity/` are justified standalone Doctrine entities (rather than `DbObject` STI rows) because they require partial composite unique indexes on `(consent_group_id, user_id)` / `(consent_group_id, subject_id)`, immutable append-only legal proof receipts, scheduled retention pruning, and high-cardinality telemetry without polluting `objects`:

- `consent_groups`, `consent_group_sites`, `consent_services` — global/group CMP configuration (`TableExportPolicy::EXCLUDED` for `consent_groups`, `consent_group_sites`, and `consent_services`).
- `consent_records`, `consent_receipts`, `consent_sync_tokens`, `consent_leak_scans`, `consent_leak_findings` — runtime/PII/audit tables (`TableExportPolicy::EXCLUDED`, with `sensitive: true` on `ip_address`, `user_agent`, and `proof_token` in `ConsentTableProvider`).
- `comment_notification_rules`, `comment_notification_deliveries`, `comment_integration_rules`, `comment_integration_deliveries` (`plugins/iikiti-comments`) — standalone outbound notification/integration configuration and async delivery-log tables matching `iikiti-forms`'s outbound delivery pattern (registered in `CommentsTableProvider` with `sensitive: true` on `recipient_emails`, `recipient`, `config_json`, and `last_error`). The primary `Comment` entity itself extends `DbObject` (STI in `objects`).
- **E-Commerce Suite (`plugins/iikiti-ecommerce-*`)**: `Product` (`plugins/iikiti-ecommerce-catalog`) extends `DbObject` (STI in `objects` with `#[DbObjectDiscriminator('product')]`). Transactional, ledger, strict-uniqueness, and PII-bearing commerce tables (`ecommerce_store_settings`, `ecommerce_currencies`, `ecommerce_exchange_rates`, `ecommerce_product_slug_registry`, `ecommerce_product_variants`, `ecommerce_warehouses`, `ecommerce_inventory_items`, `ecommerce_inventory_ledger`, `ecommerce_stock_reservations`, `ecommerce_price_lists`, `ecommerce_price_list_entries`, `ecommerce_promotions`, `ecommerce_coupons`, `ecommerce_promotion_redemptions`, `ecommerce_payment_method_configs`, `ecommerce_payment_transactions`, `ecommerce_payment_webhook_events`, `ecommerce_shipping_zones`, `ecommerce_shipping_methods`, `ecommerce_shipments`, `ecommerce_orders`, `ecommerce_return_requests`, `ecommerce_carts`, `ecommerce_cart_items`, `ecommerce_order_items`, `ecommerce_order_adjustments`, `ecommerce_refunds`, `ecommerce_digital_entitlements`, `ecommerce_subscription_plans`, `ecommerce_subscriptions`, `ecommerce_subscription_cycles`, `ecommerce_subscription_usage_records`, `ecommerce_tax_classes`, `ecommerce_tax_jurisdiction_rates`, `ecommerce_tax_source_configs`, `ecommerce_tax_exemptions`) remain justified standalone Doctrine entities because they require site-scoped unique SKU/order-number/idempotency constraints, pessimistic row locking, and strict `TableExportPolicy::EXCLUDED` isolation for financial/PII records. All FKs to `DbObject`s reference `object_identity(id)`.


- **Content Health (`plugins/iikiti-content-health/`)**: `content_health_link_scans`, `content_health_broken_links`, `content_health_review_policies`, `content_health_review_states`, and `content_health_not_found_issues` (`Version20261212010000`) are justified standalone Doctrine entities because they require site-scoped composite unique indexes (`(site_id, source_type, source_id, url_hash)`, `(site_id, object_type, object_id)`, `(site_id, referrer_path_hash, path_hash)`), high-frequency atomic `ON CONFLICT` upserts with LRU eviction and retention pruning, and `TableExportPolicy::EXCLUDED` isolation for operational scan/404 telemetry (`SITE_SCOPED` for policies and review states). All FKs to `DbObject`s reference `object_identity(id)`.


- **Content Type Schema Evolution (`src/Content/SchemaEvolution/`)**: `content_type_schema_migrations` and `content_type_schema_migration_values` (`Version20261212060000`) are justified standalone tables because they require a partial unique index for durable per-content-type migration locking (`UNIQUE (content_type_id) WHERE status IN ('running', 'finalizing')`), high-volume bulk staging/backup inserts and retention pruning, and `TableExportPolicy::EXCLUDED` isolation (with `old_value`/`new_value` marked `sensitive: true`). All FKs to `DbObject`s reference `object_identity(id)`.
- **Privacy DSAR & Retention (`plugins/iikiti-privacy-dsar/`)**: `dsar_requests`, `dsar_request_items`, `dsar_retention_policies`, and `dsar_retention_runs` (`Version20261212120000`) are justified standalone Doctrine entities because they require unique token/UUID/policy indexes, atomic download-count and verification-token updates, encrypted subject email storage (`SecretsKeyring` AEAD with `sensitive: true`), and `TableExportPolicy::EXCLUDED` isolation for requests/items/runs (`SITE_SCOPED` for `dsar_retention_policies`).
- **Communications Hub (`plugins/iikiti-communications/`)**: `EmailTemplate`, `EmailTransport`, `SubscriberList`, and `EmailCampaign` extend `DbObject` (STI in `objects` with refreshed `object_lookup`). The 7 operational tables (`comm_subscribers`, `comm_list_memberships`, `comm_messages`, `comm_webhook_events`, `comm_message_events`, `comm_suppressions`, `comm_drip_enrollments` in `Version20261212180000`) are justified standalone Doctrine entities because they require unique `(site_id, email_hash)` / `(site_id, idempotency_key)` / `(transport_id, provider_event_id)` constraints, atomic `ON CONFLICT` upserts, `FOR UPDATE SKIP LOCKED` drip scheduling, high-volume delivery telemetry, retention pruning, and `TableExportPolicy::EXCLUDED` PII isolation (`sensitive: true` on `email`, `recipient`, and token/IP/UA hashes in `CommunicationsTableProvider`). All FKs to `DbObject`s reference `object_identity(id)`.

## TranslationJob (`translationjob`)

`iikiti\CMS\Entity\Object\TranslationJob` extends `DbObject` (STI discriminator `translationjob`, `SITE_SPECIFIC = true`) with nullable `translation_job_*` columns on `objects` (added in `Version20261210000000` with refreshed `object_lookup` view) and repository `TranslationJobRepository` extending `ObjectRepository`. See `docs/bulk-content-operations.md`.
