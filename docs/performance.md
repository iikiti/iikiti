# Loading Performance & Profiling Guide

## Repeatable Multi-Regime Benchmarking

Run the local/staging benchmark runner to capture p50/p95 across warm steady-state, periodic `cache.database` TTL expiry, and post-`cache:clear` cold regimes:

```bash
php tools/perf/benchmark.php --origin=http://iikiti.localhost --warm-runs=10
```

For production-like baselines, run against an `APP_ENV=prod` host with warm metadata/query caches, reverse-proxy/Apache compression enabled, and no Web Debug Toolbar:

```bash
php tools/perf/benchmark.php --origin=https://your-site.example --warm-runs=10 --skip-cold
```

## Symfony Profiler Timing (`Stopwatch`)

`iikiti\CMS\Profiler\ProfilerTimer` wraps Symfony's `Stopwatch` (`@?debug.stopwatch`) and degrades to a direct no-op when `symfony/stopwatch` is not installed (`composer install --no-dev`).

Instrumented `iikiti.*` spans in Symfony's Performance Timeline:
- `iikiti.doctrine.discriminator_map`, `iikiti.doctrine.discriminator_retained`
- `iikiti.site_registry.populate`
- `iikiti.firewall.plugin_authenticators`
- `iikiti.security_headers.resolve`, `iikiti.security_headers.apply`
- `iikiti.proxy.resolve_token`, `iikiti.proxy.wave1`, `iikiti.proxy.wave2_fragments`, `iikiti.proxy.compose_document`
- `iikiti.render.prepare_state`, `iikiti.render.contributors`, `iikiti.render.connected_accounts`, `iikiti.render.template_manifest`, `iikiti.render.template_fragment`, `iikiti.render.template_document`, `iikiti.render.shells`, `iikiti.render.base_layout`, `iikiti.render.fragment_cache`
- `iikiti.filter.inline_css`, `iikiti.filter.inline_js`, `iikiti.filter.custom_responses`, `iikiti.filter.flush_dom`

In `dev`, `AsyncResponseDataCollector` also records `Kernel::getPluginBootMetrics()` and bounded HMAC-authenticated remote API subrequest `timings` from `/api/public/render/*`.

## Site-Aware Post-Deploy Cache Warmup

Repository cache keys include the active `site_id` and `PublishedContentContext` (`live` vs `unfiltered`). After `cache:clear` or deployment (before opening traffic), run:

```bash
php bin/console iikiti:cache:warm
# Optional: also issue anonymous homepage smoke GETs per site
php bin/console iikiti:cache:warm --http-origin=https://your-site.example
```

## Cache TTLs & Optional Backends

- `CACHE_DATABASE_TTL=300` (default content queries)
- `CACHE_BOOTSTRAP_TTL=3600` (stable bootstrap queries: `Site::findByDomain`, `Application`, `Template`, `Shell`, `ContentTypeDefinition`, `ResponseHeaderResolver`, `ConnectedAccountHeadTagContributor`, all invalidated immediately on ORM writes)
- `cache.database` does not enable `tags: true` (invalidation uses per-entity generation numbers); `cache.rendered_fragments` retains `tags: true`.
- For multi-worker production deployments, consider configuring `cache.app` with `cache.adapter.redis` or `cache.adapter.apcu` in `config/packages/cache.yaml`.

## PostgreSQL Index & Partition Notes

- `object_properties` carries composite indexes `idx_object_properties_object_name (object_id, name)` and `idx_object_properties_name_object (name, object_id)` (migration `Version20261206130000`).
- `objects` uses LIST-per-site / RANGE-per-quarter partitioning. In local dev, `pg_stat_user_indexes` reported 588 total indexes across `objects*` partitions (508 with `idx_scan = 0` under light dev traffic). Keep the partition topology intact and only drop redundant subtype indexes via a reversible migration after auditing `pg_stat_user_indexes` under representative production traffic.

## PHP-FPM / OPcache / Xdebug & Apache Recommendations (Host Config)

The workspace contains >22,000 PHP files (`src/`, `plugins/`, `vendor/`, `var/cache/`). Recommended `php.ini` / PHP-FPM settings:

```ini
opcache.enable=1
opcache.max_accelerated_files=32531
opcache.interned_strings_buffer=32
opcache.memory_consumption=256
realpath_cache_size=8192K
realpath_cache_ttl=600
; Production only:
opcache.validate_timestamps=0
```

In `php-fpm.d/www.conf`, size `pm.max_children >= 2 × expected concurrent page views` when running single-pool `PUBLIC_PAGE_RENDER_VIA_API=1` (e.g., `pm.max_children = 12` caps concurrency at 6 page views).

Disable always-on Xdebug in PHP-FPM (`xdebug.mode=off`; use trigger mode if needed).

**Apache modules required by `public/.htaccess`:** enable `mod_deflate`, `mod_brotli`, and `mod_headers` (plus `AllowOverride All` or `FileInfo` on `public/`) so Brotli/gzip compression and `Cache-Control: public, max-age=31536000, immutable` rules for content-hashed `/build/*` assets take effect. Un-hashed `/build/images/favicon.png` uses `Cache-Control: public, max-age=86400` (never `immutable`).

In development, `config/packages/dev/monolog.yaml` uses `rotating_file` (`max_files: 7`, `level: info`) to prevent `var/log/dev.log` from growing unbounded.

## Local Dev Workflow (`composer dev:refresh`)

In `APP_DEBUG=1` (`dev`), Symfony's `ConfigCache::isFresh()` checks ~3,500 container `.meta` resources (`ReflectionClassResource`, `FileExistenceResource`, etc.) on every request. When you edit PHP method bodies without changing DI signatures, `ReflectionClassResource::isFresh()` sees `filemtime >= containerMtime`, re-reflects and re-hashes the class, sees the hash still matches, and **does not rebuild the container or advance its mtime**—leaving every edited class (and its subclasses/implementors) on the reflection slow-path on every subsequent request until the cache is cleared. New/moved classes also fall back from the optimized classmap (`"optimize-autoloader": true`) to PSR-4 scanning.

Instead of running `composer update` after code edits, run:

```bash
composer dev:refresh
```

This runs `composer dump-autoload --optimize` and `php bin/console cache:clear --no-interaction` (~3 s) without touching `composer.lock` or Packagist. For production-like local profiling without the `ConfigCache::isFresh()` tax, test with `APP_DEBUG=0` or `APP_ENV=prod`.

## Public Page Composition (`PUBLIC_PAGE_INLINE_MAIN`) & Worker Budget

When `PUBLIC_PAGE_RENDER_VIA_API=1` is enabled:
- Default (`PUBLIC_PAGE_INLINE_MAIN=1`, `public_page_inline_main_default: true`): collapses `wave1` to a single `manifest?_iikiti_inline_main=1` call, reducing concurrency to **2 PHP-FPM workers** per page view and eliminating duplicate kernel boot and bootstrap work.
- Opt-out (`PUBLIC_PAGE_INLINE_MAIN=0`): `PublicPageApiProxy` issues two parallel `wave1` loopback calls (`manifest` + `@main` region), holding **3 PHP-FPM workers** per page view.

Local warm benchmark progression (`http://iikiti.localhost`, `warm_runs=5`, `dev`, `PUBLIC_PAGE_RENDER_VIA_API=1`):
- Initial baseline (default OPcache, Xdebug `develop`, broken `iikiti_plugin_boot.php`): `GET /` p50 **180.94 ms** (`wave1` 99.90 ms)
- After OPcache tuning + Xdebug removed: `GET /` p50 **154.03 ms** (`wave1` 83.60 ms)
- After Phase 1 (`iikiti_plugin_boot.php` restored, `ApplicationRegistry` `WeakMap` memoization, `ContentTypeDefinitionRepository` bootstrap cache) + fresh cache: `GET /` p50 **74.98 ms** (`wave1` 43.10 ms)
- With `PUBLIC_PAGE_INLINE_MAIN=1`: `GET /` p50 **45.93 ms** (`wave1` 21.60 ms, −39% vs `0` and −75% vs initial baseline)
- 2026-12-31 optimization pass (`warm_runs=10`, `dev`, `PUBLIC_PAGE_RENDER_VIA_API=1`):
  - Before: `GET /` p50 **80.13 ms** (p95 **92.12 ms**, `init` 30.97 ms); no `Content-Encoding` / `Cache-Control`; `tailwind` 88.0 KB, `iikiti.js` 47.8 KB, `favicon.png` 100.5 KB.
  - After (Apache `brotli`/`deflate`/`headers`, FPM tuning, dev Monolog rotation, dev Doctrine `cache.system` metadata/query cache, lazy `QueryTelemetryActivationListener`/`TelemetrySettingsManager`, `Kernel::matchesPluginBootFingerprint()` `is_link()` short-circuit, scoped Tailwind `source(none)`, lazy `tourFacade.js`, 48×48 `favicon.png`):
    - `GET /` p50 **74.79 ms** (p95 **77.46 ms**, `init` **23.95 ms**); `/admin` **35.44 ms**; `/login` **36.78 ms**
    - Wire transfer (Brotli): `GET /` **11.3 KB** (incl. dev WDT, down from 62.9 KB), `tailwind.*.css` **5.9 KB** (29 KB raw, down from 88.0 KB), `forma-2026.*.css` **2.1 KB**, `iikiti.*.js` **13.3 KB** (46 KB raw), `favicon.png` **2.5 KB** (down from 100.5 KB)
  - For single-tier `APPLICATION_ROLE=api` deployments, set `PUBLIC_PAGE_RENDER_VIA_API=0` (the `config/services.yaml` default) to eliminate the loopback double-boot (`wave1` ~38–40 ms) and halve PHP-FPM worker usage. For decoupled concurrent Fiber rendering, run a dedicated `APPLICATION_ROLE=consumer` pool separate from the API pool (see `docs/fiber-request-composition.md`).

## Optional Shared-Page Edge Caching (`edge_cache`) Rollout Checklist

When deploying behind a CDN, Varnish, or reverse shared cache (see `docs/edge-caching.md`):
1. Verify CSP hash mode (`CspHashModeProcessor`) and cookie-free anonymous responses.
2. Confirm query-string allowlists, consent/GPC behavior, publication purge webhooks, and authenticated/preview bypass.
3. Enable `edge_cache` per anonymous public site and monitor CDN hit ratio / origin offload.
4. If no shared cache sits in front of PHP, leave `edge_cache` disabled rather than setting browser `max-age` on dynamic HTML.

## Localized Property Index Rebuilds

`LocalizedPropertyIndexUpdater::rebuildSiteContext()` and `rebuildAll()` pre-filter `object_properties` by searchable/sortable property names from `ObjectPropertyDefinitionRegistry`, batch-load properties in chunks of 250, and are instrumented with `ProfilerTimer` spans (`iikiti.locale_index.rebuild_site_context`, `iikiti.locale_index.rebuild_all`) under the `doctrine` category.
