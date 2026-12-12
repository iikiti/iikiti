# Operations, Maintenance Mode & Health Console

iikiti CMS includes built-in production operations tooling under `src/Maintenance/` and the Admin SPA (`/admin#/ops`).

## 1. Maintenance & Read-Only Mode

Global (Application-wide) and per-site Maintenance and Read-Only modes can be toggled from **Operations & Health → Maintenance & Read-Only** in the Admin SPA, via the Admin API, or via the break-glass CLI.

### Modes & Precedence
1. **Global `maintenance`** — Returns HTTP `503 Service Unavailable` for all non-exempt, non-bypassed requests across all sites and pauses `BackgroundQueueRunner`.
2. **Site `maintenance`** — Returns HTTP `503` for the affected site.
3. **Global `read_only`** — Allows safe HTTP methods (`GET`, `HEAD`, `OPTIONS`), blocks mutating methods (`POST`, `PUT`, `PATCH`, `DELETE`) with HTTP `503`, and pauses `BackgroundQueueRunner`.
4. **Site `read_only`** — Blocks mutating methods for the affected site with HTTP `503`.
5. **`normal`** — Standard live operation.

### Response Format & Headers
- **HTML requests** render `templates/maintenance/503.html.twig` branded with the site/application name, optional sanitized HTTPS/root-relative `logoUrl`, plain-text `title`, `message`, and estimated return time.
- **API / JSON requests** (`/api/*` or `Accept: application/json`) receive a JSON 503 payload with `mode`, `scope`, `title`, `message`, `retryAfter`, and `estimatedEndAt`.
- All 503 responses include `Retry-After`, `Cache-Control: no-store, no-cache, must-revalidate`, `X-Robots-Tag: noindex, nofollow`, and `X-Iikiti-Maintenance`.

### Anti-Lockout & Bypass Rules
- **Always exempt:** `/healthz`, `/readyz`, `/login`, `/logout`, `/mfa*`, `/api/auth/*`, `/api/admin/ops/maintenance*`, `/api/internal/*`, `/admin*`, `/build/*`, and dev profiler routes.
- **IP / CIDR bypass:** Configure up to 100 IPv4/IPv6 addresses or CIDR ranges per policy. Global allowlisted CIDRs also apply during site-scoped maintenance.
- **Admin bypass:** When enabled (default `true`), `ROLE_ADMIN` bypasses global/site maintenance, and authorized `ROLE_SITE_MANAGER` users bypass maintenance on their assigned sites.

### Break-Glass CLI
```bash
# Inspect status
php bin/console iikiti:maintenance:mode --status
php bin/console iikiti:maintenance:mode --site=1 --status

# Enable global maintenance with IP bypass and 10-minute Retry-After
php bin/console iikiti:maintenance:mode --mode=maintenance --retry-after=600 --allow-cidr=203.0.113.10/32

# Return to normal
php bin/console iikiti:maintenance:mode --mode=normal
```

## 2. Health & Readiness Probes (`/healthz` & `/readyz`)

- **`GET /healthz` (Liveness):** Verifies PHP/kernel boot with zero database or external I/O. Always returns `200 {"status":"ok"}` with `Cache-Control: no-store`.
- **`GET /readyz` (Readiness):** Checks PostgreSQL (`SELECT 1`), `cache.app` read/write round-trip, and `var/` storage writability. Returns `200 {"status":"ok"}` or `503 {"status":"unavailable"}`. Active maintenance/read-only mode does **not** fail `/readyz` so load balancers continue serving the branded 503 page.
- **Optional Verbose Mode (`/readyz?verbose=1`):** Set `OPS_HEALTH_TOKEN` (sent via `Authorization: Bearer <token>`) and/or `OPS_HEALTH_ALLOWLIST_CIDRS` (comma-separated CIDRs) to receive component latency and status breakdown without exposing secrets or DSNs.

## 3. Messenger Failed Transport (DLQ) Console

Administrators (`ROLE_ADMIN`) can list, filter, inspect (with automatic secret redaction), retry, and discard failed Messenger messages via `/api/admin/ops/dlq/*` or the **Failed Queue (DLQ)** tab.

- Retries use Symfony's `FailedMessageRepository::prepareForRedispatch()` so `TrustStamp` is preserved under signed transports (`sign: true`).
- Envelopes that failed decoding (`MessageDecodingFailedException`) are flagged as unretryable and can only be discarded.
- Mutating operations require recent authentication (`SudoModeGuard`) and are recorded in the audit log (`dlq_message_retried`, `dlq_message_discarded`).

## 4. Partition Coverage & Expiring Resource Alerts

- **PostgreSQL Partition Coverage:** Inspects `objects` and `content_revisions` quarterly partitions across site `0` and all sites for the current and next 3 quarters, with one-click `POST /api/admin/ops/partitions/ensure` (`partitions_ensured` audit action).
- **Expiring Resource Alerts:** Built-in providers monitor `ApiToken`, `DeliveryToken`, `ConnectedAccount`, `SecretSiteKey` wrapping-key rotation/age, and `AbstractDigitalAsset` licenses.
- **Plugin Extension Point:** Plugins can implement `iikiti\CMS\Maintenance\Diagnostics\OpsHealthAlertProviderInterface` (autoconfigured via `#[AutoconfigureTag('iikiti.ops.health_alert_provider')]`) to surface custom operational alerts.
