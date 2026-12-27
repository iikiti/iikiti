# iikiti DeepL Translation Connector (`iikiti-translation-deepl`)

Opt-in site-scoped machine translation and glossary provider plugin for `iikiti-translation`.

## Features
- DeepL API v2 (`/v2/translate`, `/v2/usage`) with HTML tag preservation and configurable formality.
- Strict SSRF protection via `UriHelper` host allowlist (`api.deepl.com`, `api-free.deepl.com`), `NoPrivateNetworkHttpClient`, `max_redirects: 0`, and bounded 15s timeouts.
- Fail-closed on intranet sites (`IntranetSiteConfig::isIntranetMode()`).
- Credentials stored encrypted via `SecretsApi` (never logged or exposed).
- Draft-only writes — translated content never overwrites live locales directly.

## Configuration
1. Enable the plugin for your site: `php bin/console iikiti:plugin:enable iikiti-translation-deepl --site=1`.
2. Configure a `ConnectedAccount` and store the DeepL API key secret in `SecretsApi`.
3. Create a connector binding in Admin UI → **Translations → Connectors**.
