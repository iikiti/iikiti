# iikiti Communications Plugin (`iikiti-communications`)

Visual email template builder, modular multi-provider email transport SPI, encrypted temporary copy retention & resend, delivery monitor, signed bounce/complaint webhooks, Visual Pipelines integration, double-opt-in subscriber lists, newsletters, and drip campaigns.

## Activation & Scope
- **Slug:** `iikiti-communications` (`activation_mode: opt_in`, `scope: both`).
- Enable per site or globally via `iikiti:plugin:enable iikiti-communications` or the Admin Plugins UI.

## Modular Transport SPI & Built-in Providers
`iikiti-communications` defines `EmailTransportProviderInterface` and ships reusable generic base classes (`AbstractEmailTransportProvider`, `AbstractApiEmailTransportProvider`, `AbstractOAuthEmailTransportProvider`, `AbstractSmtpPresetTransportProvider`) plus two built-in providers:
- **Generic SMTP (`smtp`):** Custom host, port, encryption (`starttls`, `smtps`, `none`), auth mode (`auto`, `login`, `plain`, `cram-md5`, `none`), username, optional `localDomain`, and encrypted `smtpPassword`. Non-`final` so preset SMTP plugins can extend or decorate it directly. Private/loopback hosts are blocked unless application-scope `allowPrivateSmtpHosts` is enabled.
- **Default Server Mail (`system`):** Delegates to `MAILER_DSN` (`dsn` mode) or strictly allowlisted local MTA commands (`sendmail` / `native`, guarded by application-scope `allowLocalSendmail`).

Third-party relay providers ship as separate opt-in plugins:
- `iikiti-mail-ses` (Amazon SES v2 + SNS webhooks)
- `iikiti-mail-sendgrid` (SendGrid v3 + ECDSA batch Event Webhooks)
- `iikiti-mail-mailgun` (Mailgun v3 MIME + HMAC webhooks)
- `iikiti-mail-google-workspace` (Google Workspace OAuth 2.0 + Gmail API)
- `iikiti-mail-microsoft-365` (Microsoft 365 OAuth 2.0 + Graph `sendMail`)
- `iikiti-mail-postmark` (Postmark API + HTTP Basic webhooks)
- `iikiti-mail-resend` (Resend API + Svix webhooks)

## Transport API Endpoints
- `GET /api/admin/plugins/iikiti-communications/transports/providers`
- `POST /api/admin/plugins/iikiti-communications/transports` (`ROLE_ADMIN` + sudo mode)
- `PUT /api/admin/plugins/iikiti-communications/transports/{id}` (`ROLE_ADMIN` + sudo mode)
- `DELETE /api/admin/plugins/iikiti-communications/transports/{id}` (`ROLE_ADMIN` + sudo mode)
- `POST /api/admin/plugins/iikiti-communications/transports/{id}/test` (`ROLE_ADMIN`, rate-limited)
- `POST /api/admin/plugins/iikiti-communications/deliveries/{id}/resend` (`ROLE_SITE_MANAGER`, rate-limited)

## Encrypted Copy Retention, Attempt Logging & Resend
- Configurable settings: `storeMessageCopies` (default `true`), `messageCopyRetentionDays` (default `14`, 0–90), `storeSecurityEmailCopies` (default `false`), `maxResendAttempts` (default `3`, 1–10), and `maxStoredCopyBytes` (default 10 MB).
- Copies are encrypted with XChaCha20-Poly1305 AEAD (`CommMessagePayloadCipher`), preserve UTF-8 HTML/text bodies and regular/inline (`cid:`) attachments, are nulled out on DSAR erasure, and pruned hourly by `PruneExpiredMessageCopiesTask`.

## Visual Pipelines Integration
- **Triggers (`ASYNC`, `INTERNAL_ONLY`):** `comm.email_sent`, `comm.email_failed` (suppressed for alert senders / `X-Iikiti-Pipeline-Alert: 1` to prevent alert storms).
- **Action (`ASYNC`):** `comm.resend_email` (`default`, `next_priority_transport`, or `specific_transport` with tenant/ownership checks).
- **Starter Global Pipelines (`site_id = 0`, disabled by default):** `comm.global_failover_resend`, `comm.global_failure_alert`.

## Bounce & Complaint Webhooks
Configure your provider's webhook endpoint to `POST /api/communications/webhooks/{transportId}`. Multi-event batches (e.g. SendGrid) are deduplicated atomically via DBAL `INSERT ... ON CONFLICT DO NOTHING`.

## CLI Commands
- `php bin/console iikiti:communications:send-test <email> [--site-id=0] [--sender=core.asset_expiry_alert]`
- `php bin/console iikiti:communications:prune [--days=90] [--dry-run]`
