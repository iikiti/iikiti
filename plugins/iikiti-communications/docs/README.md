# iikiti Communications Plugin (`iikiti-communications`)

Visual email template builder, multi-provider transport routing, delivery monitor, signed bounce/complaint webhooks, double-opt-in subscriber lists, newsletters, and drip campaigns.

## Activation & Scope
- **Slug:** `iikiti-communications` (`activation_mode: opt_in`, `scope: both`).
- Enable per site or globally via `iikiti:plugin:enable iikiti-communications` or the Admin Plugins UI.

## Transport Configuration
Transports (`EmailTransport` DbObject) support **Amazon SES**, **Postmark**, **Resend**, and **SMTP** (with automatic primary + secondary `FailoverTransport` per category route).
- Credentials (`api_key`, `smtp_password`, `aws_access_key_id`, `aws_secret_access_key`, `webhook_secrets`) are stored encrypted via `SecretsApi` on the persisted `EmailTransport`.
- Private/loopback SMTP hosts are blocked by default unless the application-scope setting `allowPrivateSmtpHosts` is enabled.
- **DNS Deliverability:** Configure SPF, DKIM, and DMARC records with your chosen provider before sending production traffic.

## Bounce & Complaint Webhooks
Configure your provider's webhook endpoint to `POST /api/communications/webhooks/{transportId}`:
- **Amazon SES (SNS):** Configure `snsTopicArn` in transport config; SNS `SignatureVersion` 1 & 2 certificates are verified against `https://sns.<region>.amazonaws.com/...`.
- **Postmark:** Configure HTTP Basic credentials in `webhook_secrets` (supports rotation list).
- **Resend:** Configure the Svix `whsec_...` signing secret in `webhook_secrets` (5-minute replay window).
- Hard bounces and complaints automatically add a site-scoped suppression; complaints also unsubscribe active marketing memberships.

## Visual Email Template Builder
- Uses the core block editor via the `email_template` target (`BlockEditorTargetProviderInterface`), restricted to email-safe blocks (`email_section`, `email_columns`, `email_button`, `email_spacer`, `email_divider`, `email_footer`, `email_data_list`, `heading`, `inline_text`, `text`, `image`).
- `EmailRenderer` compiles trees into 600px `role="presentation"` HTML tables, expands `email_data_list` structurally, resolves schema-bound `{{ var }}` merge tags with HTML escaping (zero SSTI), and inlines CSS via `tijsverkoyen/css-to-inline-styles`.

## Subscriber Lists, Double Opt-In & Tracking
- `POST /api/communications/subscribe` returns a uniform `202` response (anti-enumeration) and sends a single-use double-opt-in confirmation link (`GET` interstitial + `POST` confirm).
- `GET|POST /communications/unsubscribe/{token}` supports RFC 8058 one-click unsubscribe.
- Marketing consent proofs are recorded on `comm_list_memberships` and bridged via `MarketingConsentRecorderInterface`.
- Open/click tracking is **off by default** (`trackingStrategy: none`). Setting `native` enables signed link redirects (resolved from `comm_messages.links` — zero open redirect) and consent-gated open pixels.

## CLI Commands
- `php bin/console iikiti:communications:send-test <email> [--site-id=0] [--sender=core.asset_expiry_alert]`
- `php bin/console iikiti:communications:prune [--days=90] [--dry-run]`
