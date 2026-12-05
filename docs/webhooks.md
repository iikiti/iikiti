# Signed Outbound Webhooks (`iikiti-webhooks`)

The `iikiti-webhooks` first-party plugin (`activation_mode: default_on`, `scope: site`) delivers **Standard Webhooks** HMAC-SHA256 signed HTTP `POST` notifications for CMS domain events (content publishing, digital assets, search, workflows, firewall security events, page path changes, plugin lifecycle, and plugin-contributed events).

## Security & Signing (Standard Webhooks)

Every outbound request includes:
- `Content-Type: application/json; charset=utf-8`
- `User-Agent: iikiti-webhooks/1.0`
- `webhook-id`: Unique delivery ID (`msg_<uuidv7>`)
- `webhook-timestamp`: Unix timestamp in seconds
- `webhook-signature`: `v1,<base64(hmac_sha256(raw_secret, "{webhook-id}.{webhook-timestamp}.{raw_body}"))>`
- `X-Iikiti-Event`: Event key (e.g. `content.published`)

Signing secrets (`whsec_<base64(32 random bytes)>`) are stored encrypted per-site via `SecretsApi` (`SiteMasterKeyManager`, XChaCha20-Poly1305) and rotated automatically by `iikiti:security:keys:rotate`.

### Dual-Secret Rotation
Rotating a subscription secret via the Admin UI or `POST /api/admin/plugins/iikiti-webhooks/subscriptions/{id}/secret/rotate` retains the previous secret for a configurable grace window (1–72 hours, default 24 hours). During that window, `webhook-signature` contains both signatures space-delimited (`v1,<current> v1,<previous>`).

### Verifying Signatures (Example: Node.js)
```js
import crypto from 'node:crypto';

export function verifyWebhook(rawBody, headers, secret, toleranceSeconds = 300) {
  const id = headers['webhook-id'];
  const ts = headers['webhook-timestamp'];
  const sigHeader = headers['webhook-signature'] || '';
  if (Math.abs(Math.floor(Date.now() / 1000) - Number(ts)) > toleranceSeconds) {
    return false;
  }
  const key = Buffer.from(secret.replace(/^whsec_/, ''), 'base64');
  const expected = 'v1,' + crypto.createHmac('sha256', key).update(`${id}.${ts}.${rawBody}`).digest('base64');
  return sigHeader.split(/\s+/).some((tok) =>
    tok.length === expected.length && crypto.timingSafeEqual(Buffer.from(tok), Buffer.from(expected))
  );
}
```

### SSRF Protection
- **Save-time validation** (`WebhookUrlValidator`): requires `https://` (unless `IIKITI_WEBHOOKS_ALLOW_HTTP=true` in local dev), rejects credentials/fragments/control characters, and blocks loopback, RFC1918, link-local, CGNAT, and private/reserved DNS records.
- **Delivery-time protection** (`WebhookHttpDeliverer`): wraps `HttpClientInterface` in `NoPrivateNetworkHttpClient` (blocking DNS rebinding), sets `max_redirects => 0`, enforces per-subscription timeouts (1–30s), and caps response body reads at 4 KiB.

## Delivery, Retries, Circuit Breaker & Production Workers

Deliveries run asynchronously on the dedicated `webhooks` Symfony Messenger transport (`doctrine://default?queue_name=webhooks`):
- **Crash-safe leases:** `DeliverWebhookHandler` atomically claims rows with a `claimed_until` lease (`timeout_seconds + 30s`).
- **Exponential backoff + jitter:** Retryable failures (`5xx`, `408`, `429`, transport/timeout errors) re-queue via `DelayStamp` (`30s * 2^(attempt-1)` capped at `3600s`, ±15% jitter, respecting `Retry-After` capped at `3600s`). Non-retryable `4xx` responses and SSRF blocks transition immediately to `dead_letter`.
- **Circuit breaker:** After 10 consecutive dead-letter failures, the subscription's circuit opens for 15 minutes (deferring queued deliveries without consuming attempts). After 25 consecutive failures, the subscription is auto-disabled. Re-enabling a subscription resets the circuit breaker.
- **Production worker recommendation:** While `BackgroundQueueRunner` processes `webhooks` by default for zero-daemon dev/small sites, production deployments should exclude `webhooks` from lazy request-termination processing and run dedicated workers:
  ```dotenv
  BACKGROUND_RUNNER_EXCLUDED_RECEIVERS=failed,webhooks
  ```
  ```bash
  php bin/console messenger:consume webhooks --time-limit=3600
  ```

## Permissions & Admin API

All endpoints under `/api/admin/plugins/iikiti-webhooks/*` require `ROLE_SITE_MANAGER` (enforced per-site via `SiteAccessPolicy`) and an active `iikiti-webhooks` plugin. Secret reveal (`POST /subscriptions/{id}/secret/reveal`) and secret rotation (`POST /subscriptions/{id}/secret/rotate`) additionally require **Sudo Mode** (`SudoModeGuard`).

## CLI Commands
- `php bin/console iikiti:webhooks:list [--site=ID]`
- `php bin/console iikiti:webhooks:test <subscription-id>`
- `php bin/console iikiti:webhooks:replay --delivery=<id>` or `--subscription=<id> --dead-letter [--limit=50]`
- `php bin/console iikiti:webhooks:prune [--days=30] [--site=ID]`

## Contributing Custom Events from Plugins
Implement `iikiti\CMS\Webhook\WebhookEventProviderInterface` (auto-tagged `iikiti.webhook.event_provider`) to register additional event descriptors in the Admin UI catalog.
