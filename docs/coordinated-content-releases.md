# Coordinated Content Releases / Campaigns

Coordinated Content Releases (`ContentRelease`) extend iikiti CMS's editorial publishing system to group heterogeneous draft changes across pages, templates, reusable blocks, navigation menus, digital assets, URL redirects, and e-commerce promotions into a single named Release Bundle.

## Key Capabilities

1. **Heterogeneous Release Bundles (`ReleaseItemAdapterInterface`):**
   - **Publishable `DbObject`s (`publishable_object`):** Pages, Templates, Shells, Lexemes, Reusable Blocks, Custom Content Entries, Site Home, Digital Assets, and plugin `#[PublishableObject]` subtypes (e.g., `Product`). Items pin a specific `ContentRevision` and track a live baseline hash for divergence detection.
   - **Navigation Menus (`navigation_menu`):** Staged full menu + `NavigationMenuItem` tree payloads with pre-publish rollback snapshots.
   - **URL Redirects (`redirect_rule`, in `plugins/iikiti-redirects`):** Staged `create`/`update`/`enable`/`disable`/`delete` operations with `RedirectRuleCache` invalidation.
   - **E-Commerce Promotions (`ecommerce_promotion`, in `plugins/iikiti-ecommerce-promotions`):** Staged `create`/`update`/`enable`/`disable`/`delete` operations.
2. **Exclusive Active-Release Membership & Conflict Detection:**
   - A PostgreSQL partial unique index (`uq_cri_active_target`) ensures any target can belong to at most one active/scheduled release per site.
   - `ReleaseConflictDetector` checks adapter availability, per-item RBAC, live divergence, and draft drift before review, approval, scheduling, and inside the publish transaction (eliminating TOCTOU races).
3. **Single Approval Gate & Atomic Publish / Grouped Rollback:**
   - Releases progress through `draft` → `in_review` → `approved` → `scheduled` → `published` → `rolled_back` / `archived` / `cancelled`.
   - `ReleasePublisher` locks `object_identity` rows in deterministic ascending ID order and applies all items inside a single PostgreSQL transaction (all-or-nothing rollback on any failure).
   - `ReleaseRollbackService` reverts all items in reverse priority order using captured `rollback_snapshot` payloads, with a post-release divergence guard (`409 Conflict` unless explicitly overridden with `force: true`).
4. **Site-Wide Shareable Preview Links:**
   - `GET /_release-preview/{tokenId}?_expiration={ts}&_hash={sig}[&path=/...]` verifies HMAC-SHA256 (`PREVIEW_SIGNING_SECRET`), enforces `max_views`/`expires_at`/`revoked_at`, sets an `HttpOnly; SameSite=Lax; Secure` signed cookie (`__iikiti_rel_preview`), and redirects to the validated relative path.
   - `ReleasePreviewRequestSubscriber` activates only on live public routes (skipping `/admin`, `/api/*`, `/_editor`, `?edit`) with zero DB overhead when the cookie is absent.
   - `ReleasePreviewResponseSubscriber` enforces non-overridable `Cache-Control: private, no-store, max-age=0`, `CDN-Cache-Control: no-store`, `X-Robots-Tag: noindex, nofollow, noarchive`, and injects a floating Release Preview banner with a CSRF-protected `POST /_release-preview/exit` form.

## REST API (Auto-Exposed to MCP)

- `GET/POST /api/content/releases`
- `GET/PATCH/DELETE /api/content/releases/{id}`
- `POST /api/content/releases/{id}/items`
- `PATCH/DELETE /api/content/releases/{id}/items/{itemId}`
- `GET /api/content/releases/{id}/diff`
- `GET /api/content/releases/{id}/conflicts`
- `POST /api/content/releases/{id}/transitions/{transition}`
- `POST /api/content/releases/{id}/rollback`
- `GET/POST /api/content/releases/{id}/previews`
- `DELETE /api/content/releases/previews/{tokenId}`

## CLI Commands

```bash
php bin/console iikiti:content:releases:publish <id> --as-user=1 [--dry-run]
php bin/console iikiti:content:releases:rollback <id> --as-user=1 [--force] [--reason="..."]
php bin/console iikiti:content:releases:process-scheduled [--limit=20] [--dry-run] [--json]
```
