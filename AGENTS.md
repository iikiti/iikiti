# Project AGENTS.md for Kilo

> This is a *project-level* Kilo configuration document.
> It supplements (does not replace) the host/workspace `AGENTS.md`.
> See `.kilo/plans/` for active work plans.

## Changelog discipline

`CHANGELOG.md` at this repo's root records every notable change.
When Kilo makes a code/config change in this workspace, **append a dated entry**
(under the current work date, e.g. `- 2026-09-13: …`) to the matching section
(`Added`, `Changed`, `Removed`, `Fixed`, `Security`) within the `## [Unreleased]`
block before finishing the task.

- Prefer one concise line per changed behaviour.
- If the section does not yet exist, create it.
- Keep the `## [Unreleased]` heading as the top section; move its contents into a
  dated release block only as part of an explicit release step.

This rule is enforced as part of Kilo's own work-checklist for this workspace.

Keep the changelog split in separate files (per day) or per version in the workspace directory "changelog".
Keep only the latest 5 sections (dated or versioned) in the top level CHANGELOG.md.
Older sections are archived in `changelog/<date>.md`.

## Documentation

For changes made that require configuration changes or user interaction, make sure to add or update existing documentation under `/docs` (for core or multi-plugin guides) or under `plugins/{slug}/docs/` (for individual plugins) and include description of the feature, a walkthrough of any relevant workflows, and installation or configuration steps required to be completed.

**Per-plugin documentation rule:** All documentation for a specific plugin MUST live under `plugins/{slug}/docs/` (never under top-level `docs/plugins/`). Enforced by `tests/Plugin/PluginDocsLocationComplianceTest.php`.

## Entity and repository conventions

All persistent CMS entities should extend `iikiti\CMS\Entity\DbObject`, and their repositories should extend `iikiti\CMS\Repository\ObjectRepository`, unless there is a specific, very good reason not to. State each exception and its rationale in `docs/database-objects.md` and keep that list current. `DbObject` uses single-table inheritance in `objects`; subtype-specific columns must be nullable. `objects.site_id = 0` means global/no site, no Site row has id 0, and identity sequences start at 1.

See `docs/database-objects.md` for the object/repository contract, global site behavior, and justified standalone entities.

## API-First

Virtually all CMS data and actions should be available through the API in a secure way.

Business logic should be handled by API methods. For instance, a controller for the web front or back-end should call the necessary API methods unless not strictly required.

## Plugin system

- **"Plugin" is the primary term.** Use `Plugin*` class names, `iikiti:plugin:*`
  commands and `/api/admin/plugins/*` routes. "Extension" is a legacy alias
  (e.g. `getEnabledExtensions()`) kept for backward compatibility only.
- Plugins are full Symfony bundles that extend `iikiti\CMS\Plugin\PluginBundle`
  and are discovered at compile time. First-party bundles shipped with the
  application live under `plugins/{slug}/`; downloaded/developer-installed
  plugins use `cms/extensions/active/` symlinks into `cms/extensions/installed/`.
- The `iikiti\` vendor namespace is reserved for plugins built by iikiti.
  Third-party plugins use their own vendor namespace.
- Themes are plugin functionality, not a separate package type or registry. A
  plugin may contain only a theme, only application code, or both.
- Every plugin ships a `plugin.json` manifest (including `activation_mode` and `scope`); see `docs/plugin-development.md` and `docs/core-vs-plugins.md`.
- Store-managed plugin installation/updates enforce checksum, Ed25519 signature,
  namespace and review-state checks; core-bundled plugins ship with the
  application release. See `docs/plugin-security.md`.
- Management is available via `iikiti:plugin:*` commands and the admin API; see
  `docs/plugin-api.md`.
- **Modular provider-plugin rule:** Multi-provider integrations (payment gateways, tax providers, shipping carriers, CDN purgers, connectors, etc.) MUST place shared SPI contracts and orchestration in a foundation plugin and ship **each third-party provider as its own separate plugin** so third-party developers can hook in additional providers cleanly via the same SPI.
- When changing behaviour here, update the relevant plugin documentation under `plugins/{slug}/docs/` and add
  a `CHANGELOG.md` entry.
- **Outbound Channel Registration:** Any plugin that creates email notifications,
  webhooks, or third-party integrations MUST register them with the core global
  Outbound Registry (`iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface`
  / `OutboundChannelRegistrar`) so administrators, managers, and marketers can
  track all outbound channels and where they are assigned.
- **Consent Compliance Requirement:** Any plugin that sets non-necessary cookies,
  uses browser storage (`localStorage`/`sessionStorage`), loads third-party
  scripts, or renders external embeds MUST declare its privacy metadata in
  `plugin.json` (`privacy` block) and/or implement
  `iikiti\CMS\Consent\ConsentDeclarationProviderInterface`, gate server-side
  tracking via `iikiti\CMS\Consent\ConsentGateInterface`, and wrap third-party
  embeds via `iikiti\CMS\Consent\EmbedConsentGateInterface` (strictly after any
  oEmbed caching). Enforced by `NoUndeclaredPluginCookieRule` (PHPStan) and
  `tests/Consent/ConsentComplianceTest.php`.
- **Email Sending Requirement:** All core features and plugins that send email
  MUST inject `iikiti\CMS\Mail\EmailSenderInterface` and register their senders
  via `iikiti\CMS\Mail\EmailSenderProviderInterface` (never inject Symfony's
  `MailerInterface`, `TransportInterface`, or `NotifierInterface` directly
  outside `src/Mail/` and `plugins/iikiti-communications/`). Enforced by
  `NoDirectMailerUsageRule` (PHPStan) and `tests/Mail/MailComplianceTest.php`.
  See `docs/email-sending.md`.
- **Audit Logging Requirement:** Any plugin that performs auditable actions
  (state mutations, configuration/settings changes, security/auth/access events,
  exports/imports, destructive CLI/batch operations, or external side effects)
  MUST record them through `iikiti\CMS\Audit\AuditRecorder` (never `AuditLogger`
  or `AuditLogEntry` directly). Custom action names MUST match
  `^[a-z][a-z0-9_]{1,31}$` and be registered via
  `iikiti\CMS\Audit\AuditActionProviderInterface`. Pass explicit `siteId:` when
  operating on a specific site, `actorType: 'system'` for CLI/cron/background
  tasks, and mark secret/credential columns `sensitive: true` in
  `TableProviderInterface`.
- **Visual Pipelines Integration Requirement:** Any new core feature, plugin, or
  material behavioral change that introduces domain lifecycle events or reusable
  operations MUST evaluate and register appropriate Visual Pipelines triggers
  (`iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface`), actions
  (`iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface` +
  `PipelineActionHandlerInterface`), and contextual editor links
  (`iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface` +
  `PipelineLinkCard` in Admin UI). Dispatch async triggers post-commit via
  `AsyncPipelineDispatcher`, never emit raw tokens/secrets/credentials in trigger
  output sockets, and document registered triggers/actions in the feature/plugin
  docs. See `docs/pipelines.md`.

## Audit Logging

All core features and plugins performing auditable actions must record them via
`iikiti\CMS\Audit\AuditRecorder` with a non-empty human-readable summary and a
registered action identifier (`AuditLogEntry::ACTIONS` for core,
`AuditActionProviderInterface` for plugins). Direct injection or invocation of
`AuditLogger` or instantiation of `AuditLogEntry` outside `src/Audit/` is
prohibited and enforced by PHPStan and `tests/Audit/AuditComplianceTest.php`.
See `docs/audit-logging.md` and `docs/plugin-api.md`.

## YAML Configuration

Use PHP Attributes where possible then fall back to YAML configuration where it is not.

## Security & Performance Standards

Security and performance are first-class engineering requirements, not afterthoughts. Every new feature, plugin, endpoint, or refactor must satisfy the following invariants:

### Security First
- **Fail closed everywhere:** Caching (edge/fragment/policy), authorization, intranet mode, preview links, and response-header resolution must fail closed on missing context, malformed cache payloads, or errors.
- **Multi-tenant & scope isolation:** Cache keys must never mix sites or publishing scopes. Key site-scoped caches by `site_id` when `SiteRegistry::hasCurrent()` is active (honoring forwarded `X-SITE-HOST` / `_site_host`) and by normalized `host` only when no site context is active; include `PublishedContentContext` (`live` vs `as_of` vs `unfiltered`) and bypass caching for transient (`id === null`), personalized, or preview responses.
- **Security headers & profiler boundaries:** Never bypass `SecurityHeadersSubscriber` outside `APP_ENV=dev` internal Symfony profiler/WDT routes (`_profiler*`, `_wdt*`). Never expose profiler diagnostics or remote timings outside `dev` + HMAC-authenticated trusted requests.
- **Safe parsing & asset minification:** Any HTML/CSS/JS parser or minifier (e.g., `InlineCssFilter` fallback) must disable all local filesystem/import reads (`canImportFile() => false`, `canImportByPath() => false`, `setMaxImportSize(0)`) and enforce output safety guards (`</style` / `</script` escape checks).
- **Outbound URL & secret hygiene:** Validate all external, webhook, and warmup URLs via `iikiti\CMS\Url\UriHelper` (require HTTPS in `prod`, `max_redirects: 0`, bounded timeouts, no embedded credentials). Never log, index, or embed secrets in cache keys; mark secret/credential columns `sensitive: true` in `TableProviderInterface`.

### Performance First
- **Cheap firewall `supports()` & lazy DI:** Main-firewall authenticators (`iikiti.main_firewall_authenticator`) must check HTTP method and path *first* before calling `PluginActivationChecker::isActive()` or touching the database. Inject `authenticate()`-only heavy dependencies via `#[AutowireServiceClosure]` so anonymous page requests never instantiate unused services.
- **Database & Doctrine discipline:**
  - Never use `LIMIT 1` (`setMaxResults(1)`) on a `LEFT JOIN` against a `OneToMany` collection (e.g., `DbObject::$properties`), as it truncates the hydrated collection.
  - Index all foreign keys and hot lookup pairs (such as `object_properties(object_id, name)` and `(name, object_id)`).
  - Avoid uncached full-view scans over `object_lookup` on hot paths; query `objects` directly when appropriate (with `object_lookup` fallback for `SchemaTool` test schemas) and keep the LIST-per-site / RANGE-per-quarter partition topology intact.
  - Batch-load related entities (`findBy(['id' => $ids])`, casting PostgreSQL `BIGINT` keys to `(int)`) instead of querying inside loops (no N+1s).
- **Caching & invalidation discipline:**
  - Use `DatabaseCacheManager` generation-based invalidation; do not enable `tags: true` on a cache pool unless callers actually use `TagAwareCacheInterface` / `invalidateTags()`.
  - Keep `DatabaseCacheManager::bumpGeneration()` race-safe across concurrent workers (read the shared pool directly before incrementing) and implement `ResetInterface` on any service holding in-request memoized state.
  - Use `CACHE_BOOTSTRAP_TTL` (`options.cacheTTL => getBootstrapTtl()`) only for stable bootstrap lookups whose ORM and direct-DBAL write paths are audited for invalidation.
  - When mutating plugins or compiled boot caches, unlink both API and `/consumer` cache files and call `opcache_invalidate(..., true)`.
  - Warm post-deploy caches with site-aware `php bin/console iikiti:cache:warm` (`siteId = 0` for domain lookup, `SiteRegistry::pushSite()` + `PublishedContentContext::runLiveOnly()` for per-site queries).
- **Symfony Profiler timing & benchmarking:**
  - Instrument new hot paths with `--no-dev`-safe `iikiti\CMS\Profiler\ProfilerTimer::measure('iikiti.<area>.<op>', ..., '<category>')` so regressions appear immediately in Symfony's Performance Timeline with zero production overhead.
  - Measure performance changes with `php tools/perf/benchmark.php` across all three regimes (warm steady-state p50/p95, periodic TTL expiry, and post-`cache:clear` cold) rather than relying on single cold outliers. See `docs/performance.md`.
- **Frontend & HTTP delivery:**
  - Lazy-split heavy SPA routes via dynamic `import()` and verify all emitted ESM chunks against the importmap (`assets/build/build-esm.mjs`).
  - Serve static theme stylesheets as content-hashed external assets under `/build/` rather than unminified inline `<style>` blocks.
  - Keep Brotli/gzip compression and `Cache-Control: public, max-age=31536000, immutable` on content-hashed `/build/*` assets (excluding un-hashed files such as `/build/images/favicon.png` and JSON manifests) in `public/.htaccess`.


## Testing & Verification Discipline

- **Keep the test database in sync:** Whenever adding or modifying Doctrine migrations, entities, or database schema, immediately run `composer test:db:migrate` and verify with `composer test:db:check` so `root_test` never drifts behind `root`. Use `composer test:db:reset` if `root_test` needs a clean re-provision. `TestDatabaseHygieneExtension` fails closed before the integration suite if `root_test` has pending migrations.
- **Always run the full suite before finishing:** Do not stop after running only targeted tests for changed files. Before completing any code, configuration, or migration change, run the full verification pipeline (`composer verify`, or `vendor/bin/phpstan analyse --memory-limit=512M`, `php -d memory_limit=512M bin/console lint:container`, `composer test:db:check`, and `composer test:ci`). The full PHPUnit suite completes in ~21 seconds.
- **1-second test budget:** Every non-exempt PHPUnit test and class hook (`setUpBeforeClass` / `tearDownAfterClass`) must finish in under 1.0 second (`SlowTestGuardExtension`). Any exemption requires `#[Group('slow')]` with a documented rationale in `docs/testing.md`.
