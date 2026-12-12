# Content Type Schema Evolution Guardrails

Modifying a `ContentTypeDefinition` field schema on a live site with existing `CustomContentEntry` rows is guarded by pre-flight impact analysis, fail-closed confirmation tokens, durable write locks, staged value migrations, and backup/restore tooling.

## Overview

1. **Dry-Run Impact Analysis (`POST /api/admin/content-types/{id}/schema/dry-run`)**:
   - Diffs the stored schema against the proposed schema and explicit `operations` (`rename`, `coerce`, `backfill`, `deprecate`, `undeprecate`, `drop`).
   - Counts affected entries per site, detects orphaned property rows, validates/coerces stored values in bounded chunks (3s budget / 20,000 values, returning up to 20 samples per change without raw values), and scans templates and `dynamic_blocks*` for `query` block references (`ct_<slug>`, `filters`, `orderBy`, `properties.<field>`, `property.<field>`).
   - Returns a short-lived HMAC-SHA256 `impactToken` (30-minute TTL) bound to content type ID, site scope, `expectedSchemaVersion`, schema hash, operations hash, and actor.
2. **Fail-Closed `PUT /api/admin/content-types/{id}`**:
   - Schema-changing PUTs require `expectedSchemaVersion` (409 `schema_version_conflict` on mismatch or omission).
   - Data-affecting or breaking changes touching existing entries, referenced fields, or orphan purges return **409 `schema_impact_confirmation_required`** with the impact report unless a valid `impactToken` is supplied.
   - Destructive operations (`drop`, `purgeOrphans`) require `delete` permission and recent authentication (`IS_AUTHENTICATED_RECENTLY`).
3. **Deprecate-Before-Drop**:
   - Removing a field from the schema payload without an explicit operation is rejected (400).
   - Fields must first be marked `deprecated` (forced `required: false`, hidden in editors, skipped on write while existing values remain readable) in an earlier schema version before they can be dropped.
4. **Staged Execution & Write Lock**:
   - Up to 500 affected values run synchronously in a single transaction; larger runs dispatch via the Batch system (`202 Accepted`).
   - A durable lock row in `content_type_schema_migrations` (partial unique index on active runs) plus PostgreSQL advisory locks (`SchemaMigrationWriteGuard`) serialize entry writes and return **423 Locked** while a migration runs.
   - Transformed values and original backups are staged in `content_type_schema_migration_values` (never touching `object_properties` until finalize), preserving `object_properties` row IDs.
5. **Restore, Prune, Repair & Unlock**:
   - Completed runs can be restored (`POST /api/admin/content-types/{id}/schema-migrations/{runId}/restore`, `delete` + recent auth) when `currentSchemaVersion === run.toVersion` and backups have not been pruned. Restore requires a confirmation token showing `modifiedSinceRun` (post-run edits to affected fields are overwritten; backfilled rows created by the run are deleted; renames are reversed across the whole type).
   - `SchemaBackupPruneTaskProvider` prunes backup rows older than 30 days (default) and sets `pruned_at`.

## CLI Reference

- `php bin/console iikiti:content-type:schema:dry-run <slug> --site=<id|0> --schema=<file.json> [--operations=<file.json>] [--format=table|json]`
- `php bin/console iikiti:content-type:schema:apply <slug> --site=<id|0> --schema=<file.json> [--operations=<file.json>] [--impact-token=<token>|--yes]`
- `php bin/console iikiti:content-type:schema:migrations <slug> --site=<id|0>`
- `php bin/console iikiti:content-type:schema:restore <slug> <runId> --site=<id|0>`
- `php bin/console iikiti:content-type:schema:repair <slug> <runId> --site=<id|0>`
- `php bin/console iikiti:content-type:schema:unlock <slug> --site=<id|0>`
- `php bin/console iikiti:content-type:schema:check [<slug>] [--site=<id|0>] [--format=table|json] [--fail-on-drift]`

## v2 Features

- **Settings Platform (`core.application.content_types`)**: Configure `schema_backup_retention_days` (default `30`) and `deprecation_grace_period_days` (default `7`, `0` = disabled) in Settings Center.
- **Deprecation Grace Periods**: Newly deprecated fields record `deprecatedAt` (UTC ISO-8601). Drops are blocked until the grace period elapses unless a Global Admin passes `bypassGracePeriod: true` (requires `delete` + recent auth, audited).
- **Value-Mapping Coercions, Additional Pairs & `onFailure: keep`**: `coerce` supports optional `valueMap` remapping, additional pairs (`text↔email/url/boolean/select/date/datetime/json`, `number↔boolean`, `media`/`taxonomy` single↔list), and `onFailure: keep` (preserves uncoercible values in a deprecated `<field>__legacy` shadow field, cleanly reversed on restore).
- **Extensible Reference Providers & Opt-in Rewriting**: `SchemaReferenceProviderInterface` / `SchemaReferenceRewriterInterface` cover Query Blocks (`BlockReferenceRewriter` using `RevisionTargetRegistry` + `ContentTargetLock` + `RevisionKind::Replace`), Template `assignments` rules, Navigation Menus, and Forms `objectMappings` (`FormObjectMappingReferenceProvider`). Pass `rewriteReferences: draft_only | draft_and_published` (bound into `impactToken`).
- **Schema Drift & Health Check**: `GET /api/admin/content-types/{id}/schema/check` and `iikiti:content-type:schema:check --fail-on-drift` report orphans, invalid values (redacted samples), broken references, and ready-to-drop deprecated fields.
- **Domain Event & Outbound Webhook**: `ContentTypeSchemaMigratedEvent` dispatches post-commit on finalize/restore and bridges to `content_type.schema_migrated` webhooks (metadata-only payload, no raw field values).
