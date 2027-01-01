# Native CRM, Chat & Accounting Connectors

iikiti ships six first-party, opt-in (`activation_mode: opt_in`, `scope: site`) connector plugins built on top of `ConnectedAccount`, `OutboundRegistry`, `SecretsApi`, and Symfony Messenger (`connectors_sync`):

| Plugin | Category | Auth / Transport | Official SDK |
|---|---|---|---|
| `iikiti-connector-slack` | Chat | OAuth 2.0 v2 + Encrypted Incoming Webhook URL | `HttpClientInterface` + `NoPrivateNetworkHttpClient` |
| `iikiti-connector-teams` | Chat | Microsoft Identity OAuth 2.0 + Encrypted Incoming Webhook URL | `microsoft/microsoft-graph` + `NoPrivateNetworkHttpClient` |
| `iikiti-connector-hubspot` | CRM | HubSpot OAuth 2.0 (bi-directional) | `hubspot/api-client` |
| `iikiti-connector-salesforce` | CRM | Salesforce OAuth 2.0 + PKCE (bi-directional) | `HttpClientInterface` + `UriHelper` |
| `iikiti-connector-quickbooks` | Accounting | Intuit OAuth 2.0 (bi-directional) | `quickbooks/v3-php-sdk` |
| `iikiti-connector-xero` | Accounting | Xero OAuth 2.0 + PKCE (bi-directional) | `xeroapi/xero-php-oauth2` |

## Setup & Configuration

1. **Enable the plugin** for the target site via Admin UI or `php bin/console iikiti:plugin:enable <slug> --site=<siteId>`.
2. **Connect an account** in **Connected Accounts**:
   - Configure OAuth environment variables (`SLACK_CLIENT_ID`/`SECRET`, `TEAMS_CLIENT_ID`/`SECRET`/`TENANT_ID`, `HUBSPOT_CLIENT_ID`/`SECRET`, `SALESFORCE_CLIENT_ID`/`SECRET`, `QUICKBOOKS_CLIENT_ID`/`SECRET`, `XERO_CLIENT_ID`/`SECRET`).
   - For Slack or Microsoft Teams Incoming Webhook mode, create a manual Connected Account and paste the HTTPS webhook URL (validated against `hooks.slack.com` / `hooks.gov-slack.com` or `*.webhook.office.com` / `*.logic.azure.com` and stored encrypted via `SecretsApi`).
3. **Create a Connector Binding** via `/api/admin/connectors/bindings` (or Admin UI → Connectors), selecting the Connected Account, sync direction (`outbound`, `inbound`, or `bidirectional`), and vendor-specific configuration (e.g., `channelId`, `defaultItemRef`, `xeroTenantId`, `defaultAccountCode`).
4. **Configure Inbound Webhooks (optional for CRM & Accounting):**
   - Point your vendor webhook to `POST /api/connectors/webhooks/{connectorKey}/{siteId}/{bindingId}`.
   - Store the vendor's webhook signing secret on the binding (requires recent sudo authentication; encrypted via `SecretsApi` on the linked `ConnectedAccount`).
   - Xero Intent-to-Receive (ITR) handshakes are handled automatically (`200 OK` empty body on valid `x-xero-signature`, `401` on invalid).

## Scheduled Polling & CLI

Enabled `inbound` and `bidirectional` bindings are polled every 15 minutes via `ConnectorPeriodicSyncTask`, or manually via:

```bash
php bin/console iikiti:connectors:sync [--plugin=iikiti-connector-hubspot] [--site=1]
```

## Security & Compliance

- **Fail-closed webhooks:** Every inbound webhook verifies plugin activation, enabled site-scoped binding, cryptographic HMAC signature, and replay window before enqueuing async processing.
- **SSRF protection:** Incoming webhook URLs and Salesforce `instance_url` are validated at both save time and dispatch time against strict vendor host allowlists with `NoPrivateNetworkHttpClient` and `max_redirects: 0`.
- **Privilege & integrity boundaries:** Inbound CRM sync only processes a strict non-privileged field allowlist (never mutates roles, passwords, or MFA). Inbound accounting sync records reconciliation state without mutating immutable order totals.
- **DSAR & zero-PII ledger:** `connector_sync_events` stores zero raw PII payloads and prunes automatically after 90 days. Note that `connector_sync_events` deduplication also provides replay protection for timestamp-less inbound webhooks (Salesforce, QuickBooks, Xero); for custom Apex Salesforce webhook signers, bind `X-Salesforce-Timestamp` into the HMAC payload. CRM and Accounting plugins implement `DataSubjectContributorInterface`.
