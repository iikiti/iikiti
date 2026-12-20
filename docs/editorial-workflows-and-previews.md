# Editorial Approval Workflows, Scheduled Publishing & Shareable Preview Links

This document covers universal editorial publishing workflows for any publishable `DbObject` (and `site_home`), automatic published-state query filtering, scheduled publishing/unpublishing, plugin workflow recommendations, and HMAC-signed shareable draft preview links.

---

## 1. Universal `DbObject` Publishing Model

Any persistent CMS entity extending `DbObject` can participate in editorial approval workflows and scheduled publishing:

1. **Attribute discovery:** Annotate a `DbObject` subclass with `#[PublishableObject]` (`src/Content/Publishing/Attribute/PublishableObject.php`), specifying `objectType`, `label`, `permissionObjectType`, `supportsUnpublish`, `publishOnCreate`, `supportsPreview`, and optional `defaultWorkflowKey`. Core `Page`, `Template`, `Shell`, and `Lexeme` are annotated out of the box.
2. **Provider discovery (for `site_home` or plugin types):** Register a service implementing `ContentPublishingTypeProviderInterface` (`iikiti.cms.content_publishing_type_provider`) to register custom `DbObject` types or virtual targets such as `site_home` and supply `PreviewTargetRendererInterface` renderers.
3. **Fail-closed initialization:** `PublishableObjectInitializerListener` (`prePersist`) initializes `is_published` (`false` unless `publishOnCreate: true`) and `publish_state` (`draft` or `published`) on newly persisted publishable `DbObject` rows.

### Built-in Workflows

Migration `Version20261129120000` seeds two core durable workflows and assigns `content_publishing` to every site:

- **`content_publishing` (default):**
  `draft` → `in_review` → `approved` → `scheduled` → `published` → `archived` (with `request_changes`, `return_to_draft`, `cancel_schedule`, `publish_now`, `start_new_draft`, `unpublish`, `archive`, `archive_draft`).
  - Submitting for review (`submit_for_review`) creates a human task in the Workflow Task Inbox (`ROLE_EDITOR`) via `WorkflowTaskSynchronizer`.
  - Starting a new draft (`start_new_draft`) from `published` keeps `is_live = true` so the live version remains visible while a new draft is edited and reviewed.
- **`content_publishing_direct` (optional):**
  `draft` → `scheduled` / `published` → `archived` for teams or content types that want scheduled publishing without an approval gate.

### Per-Site & Per-Object-Type Policies

Admins and site managers configure default and allowed workflows per site and `objectType` in `content_workflow_policies` (with `(0, '*')` as the global fallback) via:
- Admin SPA: **Workflows → Editorial publishing** (`/content/publishing`)
- REST API: `GET/PUT/DELETE /api/admin/workflows/content-policies`

When `allowEditorSelection` is enabled on a policy, editors can switch an item's workflow among the allowed definitions while it is in `draft` or `published` (blocked during `in_review`, `approved`, or `scheduled`).

---

## 2. Automatic Published-State Querying & Access Guard

### Request Context & Doctrine SQL Filter

- **`PublishedContentContext`** holds the active scope: `live`, `unfiltered`, or `as_of` (scheduled preview timestamp).
- **`PublishedFilterRequestSubscriber`** sets:
  - `live` on public storefront and `/api/public/*` routes (enabling Doctrine's `published_content` SQL filter, `PublishedObjectFilter`).
  - `unfiltered` on `/admin/*`, `/api/admin/*`, `/api/editor/*`, `/api/content/*`, `/api/internal/*`, and authenticated `?edit` requests.
- **`PublishedObjectFilter`** (`published_content`) filters `DbObject` queries automatically:
  `is_published IS NULL OR (is_published = true AND (unpublish_at IS NULL OR unpublish_at > CURRENT_TIMESTAMP))`
  (or the `publish_at <= :published_at AND unpublish_at > :published_at` window in `as_of` mode). Non-publishable infrastructure objects (`User`, `Site`, `ApiToken`, `DigitalAsset`) have `is_published = NULL` and are unaffected.

### `ObjectRepository` Overrides

Repositories extending `ObjectRepository` accept explicit per-query overrides in `$options`:

- `'filterByPublished' => bool` (`false` bypasses the live filter for a single query; `true` forces it)
- `'publishedAt' => \DateTimeInterface|string` (time-travel window check)
- `'publishStates' => list<string>` (filter by specific `publish_state` values)
- `'accessibleTo' => User|null` (restrict to live rows plus non-live rows the user can write/preview)

`DatabaseCacheManager` incorporates `PublishedContentContext::cacheDiscriminator()` and user/access scope into cache keys so draft/unfiltered reads never leak into public cache entries.

### `404` Access Guard

`ContentObjectAccessGuard::assertCanViewOrNotFound()` enforces place `metadata.visibility` rules (`public`, `permissions`, `allowCreator`) and throws `NotFoundHttpException` (`404`) when an anonymous or unauthorized user requests an unpublished, private, or restricted workflow state. Restricted-state responses served to authorized users include `Cache-Control: private, no-store, max-age=0` and `X-Robots-Tag: noindex, nofollow`.

---

## 3. Scheduled Publishing & Unpublishing

`ScheduledContentProcessor::processDue()` scans `content_publishing_states` for due `publish_at <= now` and `unpublish_at <= now` items using atomic DBAL lease claiming (`schedule_claimed_until`, 5-minute TTL), DBAL-backed bounded exponential retry backoff (1m, 5m, 15m, 60m; max 5 attempts), and admin notifications on halt.

- **In-place rescheduling:** Both `content_publishing` and `content_publishing_direct` support the `reschedule` self-loop transition (`scheduled` → `scheduled`), and `POST /api/content/publishing/{type}/{id}/schedule` also supports standalone `unpublishAt` updates on already-live items.
- **Scoped cancellation:** `DELETE /api/content/publishing/{type}/{id}/schedule?target=all|publish|unpublish` allows clearing `unpublishAt` without leaving the `scheduled` or `published` state.
- **Digital Assets:** `digital_asset` (`AbstractDigitalAsset`) is registered with `content_publishing_direct` as its default workflow. Publishing/unpublishing syncs `asset_visibility` (`public`/`private`), enforces `DigitalAssetPublishGuardInterface` and `DigitalAssetAccessPolicy`, and leaves `objects.is_published = NULL` so `PublishedObjectFilter` remains governed by `asset_visibility`.
- **Bulk & Retry:** `POST /api/content/publishing/bulk/schedule`, `POST /api/content/publishing/bulk/cancel-schedule`, and `POST /api/content/publishing/{type}/{id}/schedule/retry` provide bulk scheduling and recovery for halted items.

Execution paths:
- **Symfony Scheduler:** `DefaultScheduleProvider` dispatches `ProcessScheduledContent` every 1 minute (and `SchedulerController::runDue()` triggers due processing for `/api/internal/schedules/run-due`).
- **Scheduled Batch Task:** `ScheduledContentTaskProvider` (`content_scheduled_publishing`).
- **CLI:** `php bin/console iikiti:content:publishing:process-scheduled [--limit=50] [--dry-run] [--json]`

---

## 4. Plugin Workflow Recommendations

Plugins can register `WorkflowRecommendationProviderInterface` services (`iikiti.workflow.recommendation_provider`) to suggest additive workflow or policy updates (places, transitions, guards, actions, or policy defaults).

- **`WorkflowGraphPatcher`** validates declarative operations (`add_place`, `add_transition`, `update_transition_guards`, `update_transition_action`, `insert_place_before`, `insert_place_after`, `recommend_policy_default`) against registered guards/actions and Symfony's `WorkflowValidator`, blocking automatic transitions on content publishing workflows and blocking modifications to `core.mfa_proof_gate`.
- Site managers review dry-run diffs in **Workflows → Definitions** (`/workflows/definitions`) and can **Apply** (optionally with `forkIfShared: true` to fork core/plugin workflows into a site copy first) or **Dismiss** per site (`workflow_recommendation_states`).

---

## 5. Shareable Draft Preview Links

External reviewers without CMS accounts can inspect unpublished drafts, historical revisions, or scheduled future states via revocable, HMAC-SHA256 signed URLs:

`GET /_preview/{tokenId}?_expiration={ts}&_hash={sig}`

### Security Model

- Signed with Symfony `UriSigner` using `PREVIEW_SIGNING_SECRET` (with `APP_SECRET` fallback; see `docs/application-keys.md`) and bound to a per-link `stateSalt` hash (`tokenId`, `siteId`, `objectType`, `objectId`, `mode`, `revisionNumber`, `previewAt`).
- Enforces `expires_at`, `revoked_at`, `site_id` match, and atomic `max_views` increment (`access_count < max_views`). Any failure returns `404` without leaking target existence.
- Preview responses force non-overridable headers (`Cache-Control: private, no-store, max-age=0`, `CDN-Cache-Control: no-store`, `X-Robots-Tag: noindex, nofollow, noarchive`, `Referrer-Policy: no-referrer`), bypass `RenderedFragmentCache`, and run under an explicit `GuestApiUser` scope in split consumer deployments via `PublicPageApiProxy::preview()`.
- Never mutates Doctrine-managed entities: snapshot overlays (`PreviewRenderContext`) are applied in memory during rendering.

---

## 6. REST API & CLI Reference

### REST Endpoints (automatically exposed to MCP)

- `GET /api/content/publishing/scheduled`
- `POST /api/content/publishing/bulk/schedule`
- `POST /api/content/publishing/bulk/cancel-schedule`
- `GET /api/content/publishing/{type}/{id}`
- `POST /api/content/publishing/{type}/{id}/workflow`
- `POST /api/content/publishing/{type}/{id}/transitions/{transition}`
- `POST /api/content/publishing/{type}/{id}/schedule`
- `DELETE /api/content/publishing/{type}/{id}/schedule`
- `POST /api/content/publishing/{type}/{id}/schedule/retry`
- `POST /api/content/publishing/{type}/{id}/reopen`
- `GET /api/content/previews/{type}/{id}`
- `POST /api/content/previews/{type}/{id}`
- `DELETE /api/content/previews/token/{tokenId}`
- `DELETE /api/content/previews/{type}/{id}`
- `GET/PUT/DELETE /api/admin/workflows/content-policies`
- `GET /api/admin/workflows/recommendations` + `POST .../apply` + `POST .../dismiss`

### CLI Commands

```bash
php bin/console iikiti:content:publishing:status page 42 --as-user=1
php bin/console iikiti:content:publishing:transition page 42 submit_for_review --as-user=1 --comment="Ready"
php bin/console iikiti:content:publishing:process-scheduled --limit=50
php bin/console iikiti:content:preview-links:create page 42 --as-user=1 --mode=scheduled --at="2026-12-01T09:00:00Z" --ttl=86400 --max-views=5
php bin/console iikiti:content:preview-links:revoke <tokenId> --as-user=1
```


## Editorial Calendar & Bulk Content Operations

- See `docs/editorial-calendar.md` for the Month/Week/Agenda calendar, Kanban planning board, and `GET /api/content/publishing/scheduled` filter extensions.
- See `docs/bulk-content-operations.md` for transactional bulk publishing, workflow transitions, taxonomy/author/locale updates, and translation job creation.
- See `plugins/iikiti-editorial-comments/docs/README.md` for private block-anchored editorial review threads, `@mentions`, and `WorkflowTaskSynchronizer` integration during `in_review`.
