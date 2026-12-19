# Static Export (SSG) & JAMstack Deploy Hooks

iikiti supports dual-mode static publishing per site:

1. **Static HTML & Asset Bundle Export (`static_bundle`)** — renders publicly live `Page` and `CustomContentEntry` routes inside `PublishedContentContext::runLiveOnly()` into `{locale}/{path}/index.html`, `sitemap.xml`, `robots.txt`, `404.html`, `/build/*` assets, `iikiti-export-manifest.json` (with SHA-256 checksums), and an optional `.tar.gz` archive. Intranet-mode sites always fail closed.
2. **JAMstack Deploy-Hook Triggers (`jamstack_webhook`)** — dispatches debounced, SSRF-hardened deploy hooks to **Vercel**, **Netlify**, **Cloudflare Pages**, **GitHub Actions** (`repository_dispatch`), or **custom** endpoints signed with Standard Webhooks HMAC-SHA256 (`StandardWebhookSigner`). Webhook URLs, signing secrets, and GitHub tokens are stored encrypted per-site via `SecretsApi`.

## CLI Commands

```bash
php bin/console iikiti:export:static <siteId> [--output=DIR] [--locale=en] [--archive] [--no-assets] [--dry-run] [--json]
php bin/console iikiti:export:deploy-hook <siteId> <targetId> [--paths=/about,/blog]
```

## Admin API (`ROLE_SITE_MANAGER`)

- `GET|POST /api/site/{siteId}/static-export/targets` (Sudo Mode required on create)
- `PUT|DELETE /api/site/{siteId}/static-export/targets/{id}` (Sudo Mode required)
- `POST /api/site/{siteId}/static-export/targets/{id}/trigger`
- `GET /api/site/{siteId}/static-export/builds`
- `GET /api/site/{siteId}/static-export/builds/{buildId}/download`
