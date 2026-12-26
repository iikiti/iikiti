# Web Push Notifications (`iikiti-web-push`)

The `iikiti-web-push` plugin provides consent-gated, zero-dependency VAPID Web Push notifications for editorial updates, alerts, marketing campaigns, and Visual Pipelines.

## Features

- **Native PHP 8.5 Cryptography:** Zero external Composer dependencies — RFC 8291 (`aes128gcm`) payload encryption and RFC 8292 (ES256 VAPID JWT) signing powered by `ext-openssl` and `SiteMasterKeyManager` (XChaCha20-Poly1305 AEAD storage).
- **SSRF-Hardened Delivery:** Validates push endpoints at both subscribe time and delivery time via `UriHelper::parseAbsoluteAuthorityUrl()` and delivers over Symfony's `NoPrivateNetworkHttpClient` with zero redirects, 10s timeout, 4 KiB read cap, and bounded async batch concurrency (12 in-flight).
- **Zero-Downtime Key Rotation:** Rotating a VAPID key transitions the previous active key to `retiring` so existing browser subscriptions continue receiving pushes while `push-client.js` transparently migrates returning visitors to the new active key.
- **Consent Management Integration:** Registers `web_push_marketing` (`marketing`), `web_push_functional` (`functional`), and `localStorage` key `iikiti_web_push_prompt_state`. Server-side endpoints fail closed with `403 consent_required` if any requested topic's category is disallowed.
- **Editorial Auto-Push & Campaigns:** Supports manual drafts, scheduled campaigns (promoted every 5 minutes), and opt-in editorial auto-push on `ContentPublishingEvents::PUBLISHED` (deduplicated per `(site_id, source_object_id)` via partial unique index).
- **Visual Pipelines Integration:**
  - Action: `web_push.send_notification` (`async`, `isOutboundChannel: true`, `OutboundChannelDescriptor::TYPE_INTEGRATION`). Fails closed on unknown `topic_slugs` and prevents downgrading a `marketing` topic to `functional`.
  - Triggers: `web_push.subscribed` and `web_push.unsubscribed` (`INTERNAL_ONLY`, strictly omitting `endpoint`, `p256dh`, `auth`, and `consent_proof_token`).
  - Context Links: `web_push_hub` and `web_push_topic` (`#/pipelines?group=Web%20Push`).
- **Compliance & Privacy:** Registered with `OutboundRegistry`, `AuditRecorder`, `TableProviderInterface` (`sensitive: true` on secrets/tokens/endpoints), `CspDirectiveContributorInterface` (`worker-src 'self'`), and `DataSubjectContributorInterface` (DSAR export redacts keys; erasure revokes and wipes PII while preserving aggregate campaign counters).

## Setup & CLI

1. Activate `iikiti-web-push` for the target site.
2. Generate a VAPID keypair via the Admin UI (`/web-push` → **Setup & VAPID Keys**) or CLI:
   ```bash
   php bin/console iikiti:web-push:vapid:generate --site=1 --subject=mailto:admin@example.com
   ```
3. To rotate keys without breaking existing subscriptions:
   ```bash
   php bin/console iikiti:web-push:vapid:generate --site=1 --subject=mailto:admin@example.com --rotate
   ```
4. Send a test push or prune expired records:
   ```bash
   php bin/console iikiti:web-push:send-test --site=1 --subscription=42
   php bin/console iikiti:web-push:prune --days=90
   ```

## High-Volume Production Tuning

For high-volume deployments, add `web_push_delivery` to `BACKGROUND_RUNNER_EXCLUDED_RECEIVERS` and run a dedicated Messenger worker:

```bash
php bin/console messenger:consume web_push_fanout web_push_delivery --time-limit=3600
```

## Service Worker Composition

Web Push registers its `push`, `notificationclick`, and `pushsubscriptionchange` handlers via `WebPushServiceWorkerContributor` into the core-owned `/sw.js` Service Worker (see `docs/service-workers.md`).

- `/_push/config` returns `swUrl: "/sw.js"`.
- `/_push/sw.js` remains active as a **core-owned compatibility alias** returning the same composed worker so existing push registrations continue updating cleanly.
- `WebPushServiceWorkerContributor::supports()` checks **only** plugin activation (not the `enabled` toggle or VAPID key presence), ensuring temporarily disabling Web Push never emits a tombstone that unregisters active subscriptions.
