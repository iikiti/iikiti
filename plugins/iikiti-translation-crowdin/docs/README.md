# iikiti Crowdin Translation Connector (`iikiti-translation-crowdin`)

Opt-in site-scoped Crowdin TMS API v2 connector plugin for `iikiti-translation`.

## Features
- XLIFF 2.1 sync ledger via `translation_external_syncs`.
- Strict SSRF protection via `UriHelper` host allowlist (`api.crowdin.com`, `*.api.crowdin.com`), `NoPrivateNetworkHttpClient`, `max_redirects: 0`, and bounded 20s timeouts.
- Fail-closed inbound webhook (`POST /api/translation/webhooks/crowdin/{siteId}`) enforcing bounded body size, plugin activation, enabled binding, raw-body HMAC-SHA256 `hash_equals()` verification before JSON decoding, and replay window.
- Fail-closed on intranet sites (`IntranetSiteConfig::isIntranetMode()`).
- Draft-only imports — translated content never overwrites live locales directly.

## Configuration
1. Enable the plugin for your site: `php bin/console iikiti:plugin:enable iikiti-translation-crowdin --site=1`.
2. Store your Crowdin API token and webhook signing secret via `SecretsApi`.
3. Create a connector binding in Admin UI → **Translations → Connectors** with your `projectId`.
4. Point your Crowdin webhook to `POST /api/translation/webhooks/crowdin/{siteId}`.
