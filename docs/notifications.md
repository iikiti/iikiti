# In-App Notification Center & User Digest Preferences

Core notification subsystem (`src/Notification/`) providing a unified in-app notification bell, read/unread inbox, digest batching (`instant`, `daily`, `weekly`, `off`), and per-user channel preference routing (`in_app`, `email`, optional `web_push` via `plugins/iikiti-web-push`).

## Architecture

- **Standalone tables** (`migrations/Version20261220100000.php`): `notifications`, `user_notification_preferences`, `notification_digest_items` (FKs referencing `object_identity(id)`).
- **Channels (`NotificationChannelInterface`):**
  - `in_app`: idempotent DBAL `INSERT ... ON CONFLICT (recipient_user_id, dedupe_key) WHERE dedupe_key IS NOT NULL DO NOTHING` + shared-cache-pool unread revision bump.
  - `email`: strictly via `EmailSenderInterface` (`core.notification_instant`, `core.notification_digest`).
  - `web_push`: delegates to optional `WebPushNotificationBridgeInterface` (`plugins/iikiti-web-push/src/Notification/WebPushNotificationBridge.php`).
- **Digest batching & pruning:**
  - Hourly Symfony Scheduler tick (`ProcessNotificationDigestsMessage`) and CLI command `php bin/console iikiti:notifications:send-digests`.
  - Atomic row claiming via `SELECT ... FOR UPDATE SKIP LOCKED` + `claimed_at`.
  - Daily retention prune (`PruneNotificationsMessage`, default 90 days for read/archived rows) and CLI command `php bin/console iikiti:notifications:prune`.
- **Signed Messenger transport:** `notifications` (`sign: true`, `cooldown_strategy: { enabled: true }`, with `when@test:` `in-memory://` override).

## Admin API & SPA

- `GET /api/admin/notifications` (filterable by `status`, `category`, `siteId`)
- `GET /api/admin/notifications/unread-count` (`ETag` / `304 Not Modified`)
- `POST /api/admin/notifications/{id}/read`, `/unread`, `/archive`, `/mark-all-read`
- `GET / PUT /api/admin/notifications/preferences` (strict registry + bounds validation, audited via `notification_prefs_updated`)
- Admin SPA: Header `NotificationBell.svelte` (visibility-aware 30s polling with `If-None-Match`), `#/notifications`, and `#/notifications/preferences`.

## Compliance

- Email senders registered in `NotificationEmailSenderProvider`.
- Outbound channels registered in `NotificationOutboundChannelProvider`.
- Audit actions: `notification_prefs_updated`, `notification_digest_sent`, `notifications_pruned`.
- Table registry: `CoreTableProvider` marks all 3 tables `TableExportPolicy::EXCLUDED` with `sensitive: true` on `body`/`payload`.
- DSAR: `NotificationDataSubjectContributor` exports & erases `recipient_user_id`/`user_id` and anonymizes `actor_user_id`.
