# Service Workers

iikiti serves a **single root-scoped Service Worker** per site from core so that multiple plugins (such as `iikiti-web-push` and `iikiti-pwa`) can share scope `/` without overwriting one another.

## Endpoints

- `GET /sw.js` (primary)
- `GET /_push/sw.js` (core-owned compatibility alias)

Core owns the `/_push/sw.js` alias deliberately: existing browser push registrations update-check against the script URL they were originally registered with. Keeping the alias in core ensures those registrations continue receiving updates — or the cleanup tombstone — even if `iikiti-web-push` is later uninstalled.

Both routes:
- Respond with `Content-Type: application/javascript; charset=utf-8`, `Service-Worker-Allowed: /`, `Cache-Control: no-cache`, and a strong `ETag`.
- Run at route priority `50` (above the page catch-all) and never start a session.
- Are exempt from intranet login and SSO redirects (browsers reject redirected worker scripts).
- Never allow static files at `public/sw.js` or `public/manifest.webmanifest` to shadow the routes.
- Proxy to the API runtime when `APPLICATION_ROLE=consumer`.

## Contributor Contract

Implement `iikiti\CMS\ServiceWorker\ServiceWorkerScriptContributorInterface` (autoconfigured via `#[AutoconfigureTag('iikiti.cms.service_worker_contributor')]`):

- `getKey(): string` — unique contributor identifier.
- `getPriority(): int` — lower values appear earlier in the composed script.
- `supports(Site $site): bool` — evaluated per request against memoized settings so plugin/site changes take effect immediately without stale multi-source cache invalidation.
- `contribute(Site $site): ServiceWorkerFragment` — returns deterministic JavaScript plus `versionInputs`, `needsFetchHandler`, and `activeCachePrefixes` (entries starting with `iikiti-`).

### Rules & Limitations

- Fragments **must not** contain secrets, user data, or request-derived values.
- Fragments **must not** call `self.skipWaiting()` or `self.clients.claim()`; `ServiceWorkerComposer` owns the `install` and `activate` lifecycle handlers and deletes stale `iikiti-*` caches not matching any fragment's `activeCachePrefixes`.
- `navigationPreload` is enabled only when at least one fragment sets `needsFetchHandler: true`.
- Each fragment is wrapped in a `try { (function () { ... })(); } catch (err) {}` block. **Limitation:** this only isolates errors thrown during initial script evaluation, not asynchronous errors inside event handlers.

## Tri-State Fail-Safe Behavior

`ServiceWorkerComposer::compose()` returns one of three states:

1. **Active (`200 OK`):** one or more contributors supported the site.
2. **Tombstone (`200 OK`):** it was positively determined that zero contributors supported the site. The tombstone deletes all `iikiti-*` caches and calls `self.registration.unregister()` **only if** `await self.registration.pushManager.getSubscription()` returns `null`.
3. **Error (`503 Service Unavailable`, `Cache-Control: no-store`):** site resolution failed or a contributor threw an exception. Returning `503` causes browsers to retain the previously installed worker rather than unregistering active push subscriptions.

## CSP

`CoreServiceWorkerCspDirectiveContributor` emits `worker-src 'self'` globally so both web-push-only and PWA sites can register `/sw.js`.
