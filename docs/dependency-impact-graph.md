# Cross-Entity Dependency & Impact Graph

`iikiti` maintains a unified, extensible reverse-reference dependency index (`entity_references`) alongside the specialized `reusable_block_usages` and `digital_asset_usages` tables (bridged via `FederatedUsageProviderInterface`).

Before deleting, unpublishing, disabling, or renaming content or configuration, editors see a unified **Used By** impact report and broken-reference warnings across core and active plugins.

## Architecture

- **Database table:** `entity_references` (migration `Version20261220120000`), registered in `CoreTableProvider` with `TableAuditPolicy::DISABLED` and `TableExportPolicy::EXCLUDED`.
- **Contracts (`src/Content/Reference/`):**
  - `ReferenceContributorInterface` (`#[AutoconfigureTag('iikiti.content.reference_contributor')]`) — declares `getSourceEntityClasses()`, `resolveEntitySource()`, `extractReferences()`, and `iterateSourceIds()`. Keeping source-class mapping on contributors prevents core from hardcoding optional plugin entities.
  - `EntityDescriptorResolverInterface` (`#[AutoconfigureTag('iikiti.content.entity_descriptor_resolver')]`) — batch-loads canonical `EntityRef` metadata without published-only filtering so draft targets are distinguished from deleted/missing targets.
  - `FederatedUsageProviderInterface` (`#[AutoconfigureTag('iikiti.content.federated_usage_provider')]`) — bridges `reusable_block_usages` and `digital_asset_usages` without duplicating edges.
  - `EntityReferenceTypeAliases` — normalizes legacy/alias entity names (`customcontententry` ↔ `custom_content_entry`, `reusableblock` ↔ `reusable_block`, `navigationmenu` ↔ `navigation_menu`, etc.).
- **Lifecycle sync:**
  - `EntityReferenceSyncSubscriber` appends updates in Doctrine `onFlush()`, writes DBAL updates in `postFlush()`, tracks `ContentPublishingState` transitions (`target_unpublished`, `target_archived`, restore on republish), and handles `PagePathsChangedEvent` (`path_changed`).
  - `ReferenceTriggerDispatchSubscriber` drains `PendingReferenceTriggerQueue` strictly post-commit on `kernel.terminate` (skipping HTTP `>= 500`) / `console.terminate` so `AsyncPipelineDispatcher` never triggers a recursive ORM flush inside `postFlush()`.

## Core & First-Party Contributors

- **Core:** `Page`, `ReusableBlock`, `CustomContentEntry`, `NavigationMenu` (and `NavigationMenuItem`), `Template`, `Shell`, and `Pipeline` (and `PipelineBinding` / `PipelineVersion`).
- **Plugins:** `iikiti-forms` (`FormDefinition` + DBAL `form_confirmations`), `iikiti-redirects` (`RedirectRule`), `iikiti-ecommerce-catalog` (`Product`), `iikiti-ecommerce-bundles` (`ProductBundle`, `BundleComponent.component_variant_id`, `MerchandisingRule`), `iikiti-ecommerce-promotions` (`PriceListEntry`, `Promotion`), and optional broken-reference summary integration in `iikiti-content-health`.

## Impact Guards & Broken-Reference Warnings

- **Backend `409 Conflict` guards (`ImpactGuardService`):** Applied to manual delete/unpublish/disable endpoints after auth, permission, sudo, and lock checks. Pass `?force=1` (or JSON `force: true` where supported) to override; overrides are audited via `impact_override_confirmed`. Automated `ScheduledContentProcessor` unpublishes and `FormDefinition` autosaves are explicitly excluded.
- **Pre-publish advisory warnings:** `BrokenReferencePrePublishCheck` emits `SEVERITY_WARNING` violations, accessible via `PrePublishCheckRunner::collectWarnings()` / `checkAll()`.
- **Admin SPA (`@iikiti/ui` / `@iikiti/admin`):** `ImpactGraphModal`, `BrokenReferencesBanner`, `UsedByBadge`, and centralized **Broken References** route (`#/content/broken-references`).

## Admin REST API

All endpoints live under `/api/admin/references`, require an authorized active `SiteRegistry` context, and enforce per-type read authorization:

- `GET /api/admin/references/impact?targetType=&targetId=&action=delete|unpublish|disable|archive|rename|inspect&limit=50&offset=0`
- `GET /api/admin/references/outgoing?sourceType=&sourceId=&brokenOnly=0|1`
- `GET /api/admin/references/broken?sourceType=&targetType=&reason=&page=1&limit=50`
- `POST /api/admin/references/counts` (max 200 items)
- `POST /api/admin/references/rebuild` (`ROLE_SITE_MANAGER`)

## CLI Rebuild

```bash
php bin/console iikiti:references:rebuild
php bin/console iikiti:references:rebuild --site-id=1 --type=page
```

Rebuilds suppress `core.references.broken_detected` triggers and record `references_rebuilt` via `AuditRecorder` (`actorType: 'system'`).

## Visual Pipelines Trigger

- **`core.references.broken_detected`** (`ASYNC`, `INTERNAL_ONLY`) — output sockets: `site_id`, `target_type`, `target_id`, `broken_reason`, `impacted_count`.

## Audit Actions

- `references_rebuilt` — logged by CLI/API index rebuilds.
- `impact_override_confirmed` — logged when `?force=1` overrides a blocking impact conflict.
