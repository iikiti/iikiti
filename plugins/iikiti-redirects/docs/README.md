# URL Redirect Manager & 404 Monitor (`iikiti-redirects`)

The `iikiti-redirects` bundled plugin provides a site-scoped URL redirect registry (`301`, `302`, and `410` rules), automatic `301` redirect creation whenever a `Page` slug or hierarchical path changes, and bounded `404` hit tracking so editors can discover and resolve broken links.

- **Slug:** `iikiti-redirects`
- **Activation Mode:** `default_on` (active on all sites unless explicitly disabled per site)
- **Scope:** `site`

---

## Features & Matching Precedence

Redirect rules are evaluated **pre-page** on `GET` and `HEAD` requests (after `RouterListener`, `Initializer`, `FirewallRequestSubscriber`, and Symfony `FirewallListener`), allowing explicit redirects to override live pages while enforcing strict safety guards:

1. **Exact** (`exact`) — O(1) lookup on normalized lowercase path (leading `/`, trailing `/` stripped).
2. **Prefix** (`prefix`) — ordered by `priority ASC`, longest `source_pattern DESC`, `id ASC`. Matching is segment-boundary safe (`/blog` matches `/blog` and `/blog/post`, not `/blogger`) and appends the remaining suffix to the target URL.
3. **Regex** (`regex`) — ordered by `priority ASC`, `id ASC`. Supports `$1`–`$9` capture substitution into `target_url` with bounded PCRE backtrack/recursion limits and post-substitution location validation.

### Safety Guards & Exclusions

- **Reserved system prefixes** (`ReservedRoutePrefixRegistry`: `/admin`, `/api`, `/login`, `/_editor`, `/_preview`, `/_fragments`, `/_firewall`, `/plugin-assets`, etc.) and the root path `/` are never allowed as redirect sources and are skipped at runtime.
- **Authenticated Editor Mode:** Requests with `?edit` bypass redirect evaluation **only** when the user is authenticated with `ROLE_EDITOR`, allowing editors to edit overridden pages without exposing an unauthenticated bypass.
- **Target URL Validation:** Relative paths (including `/`) and `http://`/`https://` URLs (when `allow_external_targets` is enabled) are allowed. Protocol-relative (`//evil.com`), backslash-prefixed (`/\evil.com`), `javascript:`, `data:`, and control/CRLF characters are rejected.
- **ReDoS & Loop Protection:** Regex rules require `ROLE_SITE_MANAGER`, are capped at 255 characters and 100 enabled rules per site, reject backreferences/recursion/catastrophic nested quantifiers, and are evaluated with bounded PCRE limits. Exact rules reject self-redirects and multi-hop cycles.

---

## Controller Method Targets (Internal Dispatch)

Site Managers (`ROLE_SITE_MANAGER`) can create rules with `actionType: "controller"` to dispatch a matched URL directly to an existing Symfony `#[Route]` controller method without an HTTP `3xx` redirect:

- **Opt-Out Discovery (`RedirectControllerTargetRegistry`):** All Symfony `#[Route]` controller methods allowing `GET` are opted in by default unless they declare `options: ['redirect_optout' => true]`.
- **Automatic Security Exclusions:** Internal/firewall-restricted prefixes (`/api`, `/admin`, `/_`, `/forms`, `/admin-plugins`, `/plugin-assets`, `/logout`, `/mfa`), internal `_`-prefixed route names, and the catch-all `page` route are automatically excluded. Public routes exposed on the `main` firewall should enforce any required authorization via controller-level `#[IsGranted]` / `#[RequiresPlugin]` attributes or set `options: ['redirect_optout' => true]`.
- **Parameters & Captures:** Optional `controllerParams` (key-value map, rejecting `_`-prefixed keys) are validated against the Symfony route's declared parameters and anchored `\A(?:...)\z` requirements; `regex` rules support `$1`–`$9` capture interpolation.
- **Admin UI:** The **Redirects & 404s** screen uses the global `@iikiti/ui` `SearchableSelect` component populated from `GET /api/admin/plugins/iikiti-redirects/controller-targets`, displaying and searching across controller name, method name, route name (if defined), and route path.

---

## Automatic 301 Redirects on Page Move/Rename

When `auto_create_on_page_move` is enabled (default `true`), `PagePathChangedSubscriber` listens to `PagePathsChangedEvent` from `PagePathManager`:

- Creates/updates an `exact` `301` redirect from each changed page's previous path to its new path (including all cascaded descendant pages).
- **Chain Flattening:** Existing auto-generated `exact` rules targeting the old path are updated to point directly to the new path (`A -> B -> C` becomes `A -> C`).
- **Reclaim Guard:** If a page moves to a path that already has an `exact` redirect, auto-generated rules at that path are removed and manual rules are disabled so the page is not shadowed or looped.
- Running `php bin/console iikiti:pages:rebuild-paths` does **not** emit path-change events.

---

## Bounded 404 Monitor

Public `404` responses on non-reserved `GET`/`HEAD` paths are recorded asynchronously in `KernelEvents::TERMINATE`:

- Query strings are stripped before hashing (`(site_id, path_hash)` unique upsert) to prevent cardinality explosion.
- No client IP addresses are stored; referrers are stripped of query strings and userinfo, and user agents are truncated to 255 characters.
- Common scanner noise (`*.php`, `*.env`, `/.git/*`, `/wp-admin/*`, etc.) is ignored via `ignored_404_patterns`.
- Each site enforces a hard `max_404_entries` cap (default `5000`, range `100..50000`) by evicting the oldest `open` rows on new inserts.
- Scheduled task `redirects_not_found_prune` and CLI `iikiti:redirects:prune-404` prune unresolved entries older than `retention_days` (default `30`).

---

## Admin UI, API & CLI

- **Admin UI:** Navigate to **Redirects & 404s** (`/redirects`) to manage rules, resolve/ignore 404s, test URLs, import/export CSV, and edit per-site settings.
- **REST API** (all guarded by `#[RequiresPlugin('iikiti-redirects')]`):
  - `GET /api/admin/plugins/iikiti-redirects/controller-targets`
  - `GET/POST /api/admin/plugins/iikiti-redirects/rules`
  - `GET/PATCH/DELETE /api/admin/plugins/iikiti-redirects/rules/{id}`
  - `POST /api/admin/plugins/iikiti-redirects/rules/test`
  - `POST /api/admin/plugins/iikiti-redirects/rules/import` (`ROLE_SITE_MANAGER`, supports `dryRun`)
  - `GET /api/admin/plugins/iikiti-redirects/rules/export`
  - `GET/DELETE /api/admin/plugins/iikiti-redirects/not-found`
  - `POST /api/admin/plugins/iikiti-redirects/not-found/{id}/resolve`
  - `PATCH/DELETE /api/admin/plugins/iikiti-redirects/not-found/{id}`
  - `GET/PUT /api/admin/plugins/iikiti-redirects/settings` (`ROLE_SITE_MANAGER`)
- **CLI:**
  - `php bin/console iikiti:redirects:test <siteId> <path> [--query=...]`
  - `php bin/console iikiti:redirects:prune-404 [--site=<siteId>] [--days=<days>]`

---

## Per-Site Configuration

Stored under `plugins.configuration.iikiti-redirects`:

| Key | Default | Description |
| --- | --- | --- |
| `auto_create_on_page_move` | `true` | Automatically create/flatten 301 redirects when a Page path changes. |
| `track_404` | `true` | Record public 404 hits in `redirect_not_found_logs`. |
| `max_404_entries` | `5000` | Hard per-site row cap (`100..50000`) with oldest-open LRU eviction. |
| `retention_days` | `30` | Retention window (`1..365` days) for scheduled/CLI 404 pruning. |
| `allow_external_targets` | `true` | Allow `http://` and `https://` redirect targets in addition to relative paths. |
| `ignored_404_patterns` | `["*.php", "*.env", ...]` | Glob patterns excluded from 404 tracking. |

## Cross-Entity Dependency & Impact Graph

Registers `RedirectReferenceContributor` and `RedirectEntityDescriptorResolver` (`sourceType`/`targetType`: `redirect`) to track `source_page_id` and internal `target_url` references. `RedirectRuleAdminController::delete()` enforces HTTP `409 Conflict` impact guards (`?force=1`). The Admin UI uses `ImpactGraphModal` from `@iikiti/ui`. See `docs/dependency-impact-graph.md`.
