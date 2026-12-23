# iikiti GeoIP & Edge Geo-Routing (`iikiti-geo-routing`)

Privacy-safe visitor country/region resolution combining trusted CDN geo headers (`CF-IPCountry`, `CloudFront-Viewer-Country`, `Fastly-Geo-Country`, `X-Geo-Country`) and local MaxMind GeoLite2 (`.mmdb`) databases via `maxmind-db/reader`.

## Architecture

- **Core Contract (`src/Geo/`):** Neutral `GeoLocation`, `EuCountryList`, `GeoResolverInterface`, and `NullGeoResolver` default.
- **Plugin (`plugins/iikiti-geo-routing/`):** `activation_mode: opt_in`, `scope: both`. Overrides `GeoResolverInterface` deterministically via `GeoResolverCompilerPass`.
- **Privacy by design:** Only coarse geography (`country`, `region`, `continent`, `isEu`, `source`) is exposed. Client IPs are never stored in the database, logged in audits, returned in public JSON, or emitted to Visual Pipelines.

## Installation & Configuration

1. Configure Symfony `TRUSTED_PROXIES` so `$request->isFromTrustedProxy()` accurately identifies your CDN/reverse proxy.
2. Provision a local MaxMind GeoLite2 Country or City `.mmdb` file and set:
   - `GEO_ROUTING_MMDB_PATH=/path/to/GeoLite2-Country.mmdb` (optional; admin UI-supplied paths are strictly confined to `var/geoip/` with post-`realpath()` symlink validation)
   - `GEO_ROUTING_PROVIDER_ORDER=mmdb_first` (`mmdb_first` default, `headers_first`, `headers_only`, `mmdb_only`)
   - `GEO_ROUTING_HEADER_PRIORITY=` (defaults to empty `[]` for spoof safety — explicitly opt in to e.g. `cloudflare`, `cloudfront`, `fastly`, or `generic` only for headers your edge injects and strips)
   - `GEO_ROUTING_TRUST_HEADERS=1` (optional override for dev/internal environments behind proxies without Symfony trusted proxy CIDR config)
3. Enable `iikiti-geo-routing` at the application or site level.

## Edge-Cache Safety & Redirect Opt-Out

- When a site has **no** active server-side `redirect`/`block` rules (or `serverRoutingEnabled: false`), origin HTML remains 100% edge-cacheable.
- Server-side `block` (`403`/`451`) rules apply to **all** HTTP methods and cannot be bypassed.
- Server-side `redirect` (`302`/`307`) rules apply to `GET`/`HEAD` and respect the opt-out query `?geo_no_redirect=1` or cookie `iikiti_geo_no_redirect=1`.
- The client-side suggestion banner (`/plugin-assets/iikiti-geo-routing/dist/geo-banner.js` + `geo-banner.css`) fetches `GET /_iikiti/geo/context` (`Cache-Control: private, no-store`) asynchronously, checks `window.iikiti.consent.isAllowed('functional', 'iikiti-geo-routing')` + GPC before writing `localStorage` key `iikiti_geo_suggestion_dismissed`, and dispatches the cancelable `iikiti:geo:switch` CustomEvent when a suggestion button has no `targetUrl`.
- Invoking server-side `redirect`/`block` rules or Twig `iikiti_geo_context()` immediately calls `RequestCacheTagCollector::markUncacheable()`.

## Integrations

### Request Firewall (`geo.match`)
Use the `geo.match` condition in firewall policies with `countries`, `regions` (`CC-RR`), `continents`, `isEu`, `negate`, and `matchUnknown` (default `false` to prevent accidental lockouts when geo cannot be resolved). Header lookups strictly honor `FirewallRequestContext::$fromTrustedProxy`.

### Experiments (`geo.*`)
`iikiti-experiments` evaluates `geo.country`, `geo.region`, `geo.continent`, and `geo.is_eu` server-side via `/_iikiti/experiments/evaluate`.

> **Note on unresolved geo semantics:** In `PersonalizationRuleEvaluator`, `neq` and `not_in` evaluate to `true` when geo is unresolved (`null`), matching existing `utm.*` behavior. In contrast, Firewall `geo.match` defaults `matchUnknown` to `false` to fail closed against accidental lockouts.

### Consent Management
`plugins/consent-management` delegates to the shared core `GeoResolverInterface` first and falls back to its existing header/env logic if empty.

## API, CLI & Visual Pipelines

- **Public endpoint:** `GET /_iikiti/geo/context` (rate-limited, `private, no-store`, consumer-mode safe).
- **Admin API:**
  - `GET/PUT /api/admin/geo-routing/settings` (`ROLE_ADMIN`)
  - `GET/PUT /api/site/{siteId}/geo-routing/settings` (`ROLE_SITE_MANAGER`)
  - `GET/POST/PUT/DELETE /api/site/{siteId}/geo-routing/rules[/{id}]` (`ROLE_SITE_MANAGER`)
  - `POST /api/site/{siteId}/geo-routing/test` (`ROLE_SITE_MANAGER`)
- **CLI:**
  - `php bin/console iikiti:geo:status`
  - `php bin/console iikiti:geo:lookup <ip>`
- **Visual Pipelines:** Trigger `geo.routing_matched` (ASYNC, no IP) and action `geo.check_country`.
- **Audit Actions:** `geo_rule_created`, `geo_rule_updated`, `geo_rule_deleted`, `geo_settings_updated`, `geo_app_settings_updated`.
