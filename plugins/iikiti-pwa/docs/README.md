# iikiti PWA & Offline (`iikiti-pwa`)

Provides a per-site Web App Manifest, accessible install prompt UI, configurable precache / runtime caching strategies for static sites and documentation portals, and branded offline fallback pages.

Coexists cleanly with `iikiti-web-push` by contributing to the single core-owned `/sw.js` Service Worker (see `docs/service-workers.md`).

## Activation & Configuration

1. Activate `iikiti-pwa` per site (`activation_mode: opt_in`, `scope: site`).
2. Configure settings under **Admin → Settings → PWA & Offline Mode** (namespace `plugin.iikiti-pwa`):
   - **Web App Manifest:** `enabled`, `name`, `shortName`, `description`, `startUrl`, `display`, `orientation`, `themeColor`, `backgroundColor`, `icon192AssetId`, `icon512AssetId`, `iconMaskableAssetId` (PNG/WebP DAM assets; no server resizing).
   - **Install Prompt:** `promptMode` (`manual`, `soft_banner`, `floating_button`), `promptDelaySeconds`, `promptTitle`, `promptMessage`, `iosInstructions`.
   - **Offline Fallback:** `offlineEnabled`, `requireFunctionalConsent` (default `true`), `fallbackMode` (`builtin` or `page`), `fallbackPageId`, `offlineHeading`, `offlineMessage`, `offlineLogoAssetId`.
   - **Offline Caching:** `preset` (`off`, `static_site`, `docs_portal`, `custom`), `precacheUrls` (max 50), `routeRules` (max 20), `navigationTimeoutMs` (1000–10000), `cacheVersion` (int ≥ 1).
3. Monitor status and bump cache version under **Admin → PWA & Offline** (`#/pwa`).

## Endpoints

| Endpoint | Description |
|---|---|
| `GET /manifest.webmanifest` | Site Web App Manifest (`application/manifest+json`, `public, max-age=300`, ETag; `404 no-store` when disabled). |
| `GET /_pwa/config` | Public client configuration including `consentEnforced` and `cacheVersion`. |
| `GET /_pwa/offline` | Self-contained branded offline fallback HTML (inline CSS allowed via CSP SHA-256 hash). |
| `GET /api/admin/plugins/iikiti-pwa/status` | Installability & safety checklist (`ROLE_SITE_MANAGER`). |
| `POST /api/admin/plugins/iikiti-pwa/cache/bump` | Increments `cacheVersion` via `SettingsManager::save()` and dispatches `iikiti-pwa.cache_version_bumped`. |

All public endpoints proxy through the API runtime when `APPLICATION_ROLE=consumer`.

## Caching Safety & Presets

- **Intranet sites:** offline caching is automatically disabled.
- **Content-hashed assets only:** `static_site` and `docs_portal` presets use the regex `^/build/.*\.[0-9a-f]{8,16}\.(js|mjs|css|woff2?|svg|png|jpe?g|webp|avif)$`. Un-hashed files (`importmap.json`, `manifest.json`, `entrypoints.json`, `favicon.png`) are never cached with `cache_first`.
- **Default-deny fetch handler:** only `GET`, same-origin, non-`Range`, non-reserved paths matching a rule are intercepted.
- **Split storability guard:** HTML/navigations require `200`, `type === 'basic'`, no `no-store`, and `X-Iikiti-Offline: allow` (emitted via `AnonymousLiveResponsePredicate` without requiring edge-cache opt-in). Static assets require the content-hash regex or `/api/public/assets/` with `Cache-Control: public`.
- **Purge on auth boundaries:** `PwaSessionBoundarySubscriber` emits `X-Iikiti-Offline: purge` on authenticated and logout responses. The runtime checks `purge` on every intercepted response before the storability guard and deletes `iikiti-pwa-*-runtime`. `Clear-Site-Data` is intentionally not used because `"cache"` does not clear Cache Storage and `"storage"` would destroy push subscriptions and consent preferences.

## Consent Compliance

Declared via `PwaConsentDeclarationProvider`:
- `localStorage` `iikiti_pwa_install_state` (`functional`)
- `cacheStorage` `iikiti-pwa-*` (`functional`)

When `requireFunctionalConsent` and `consentEnforced` are both `true`, the Service Worker stores nothing until the page client confirms functional consent via `iikitiConsent` (`iikiti:consent:updated`). Revocation purges all PWA caches.

## Audit & Outbound Channels

- **Audit:** Settings changes and `cacheVersion` bumps go through `SettingsManager::save()`, which records `settings_updated` with `changedKeys` automatically.
- **Outbound channels / Email:** None.

## Visual Pipelines

- **Trigger:** `iikiti-pwa.cache_version_bumped` (async, post-commit via `AsyncPipelineDispatcher`).
- **Action:** `iikiti-pwa.bump_cache_version` (increments `cacheVersion`).
- **Context link:** `pwa_hub` → `#/pipelines?group=PWA%20%26%20Offline`.

Example: connect a *Content Release Published* trigger to `iikiti-pwa.bump_cache_version` so offline visitors refresh after major launches.

## Troubleshooting & Browser Notes

- **Service Worker updates:** browsers check `/sw.js` on navigation (at most every 24h) and respect `Cache-Control: no-cache`. Use **Bump Cache Version** to invalidate precached and runtime entries on the next update.
- **iOS Safari:** `beforeinstallprompt` is not fired; when `iosInstructions` is enabled, visitors see a dismissible "Share → Add to Home Screen" guide.
