# CMS Migration Importers (`iikiti-importers`)

`iikiti-importers` is a first-party, site-scoped migration plugin providing a pluggable importer framework built on top of `SiteTransferImporter`, `BatchManager`, `CustomContentEntryManager`, `TaxonomyService`, `DigitalAssetManager`, and optional `iikiti-redirects` integration.

## Supported Sources

| Driver Key | Input Mode(s) | Accepted Extensions | Notes |
| --- | --- | --- | --- |
| `wordpress_wxr` | `upload` | `.xml`, `.wxr`, `.zip` | Streaming `XMLReader` (`LIBXML_NONET`), strips Gutenberg comments, maps categories/tags/custom terms, attachments, hierarchy, and legacy permalinks. |
| `drupal` | `upload`, `remote_url` | `.json`, `.zip` | Supports live paginated Drupal JSON:API pulls (optional Bearer/Basic auth stored encrypted in `import_run_credentials`) and uploaded JSON:API, Views Data Export, or Single Content Sync bundles. |
| `markdown` | `upload` | `.md`, `.markdown`, `.zip` | YAML frontmatter (`symfony/yaml`), built-in CommonMark-subset converter, co-located relative media resolution, `aliases`/`redirect_from` 301 generation. |
| `csv` | `upload` | `.csv`, `.zip` | Streaming `SplFileObject`, UTF-8 BOM stripping, configurable delimiter, column mapping, multi-value taxonomy columns, and local/remote media references. |

> **Note:** ZIP archive imports require PHP's `ext-zip` extension. Extraction enforces Zip-Slip path confinement, symlink rejection, and Zip-Bomb limits (max 10,000 entries / 512 MiB uncompressed).

## Workflows

### Admin SPA Wizard
Navigate to **Migration Importers** (`/importers`, requires `ROLE_SITE_MANAGER`):
1. **Source & Upload**: Pick a driver, upload a file/ZIP (or configure a live Drupal JSON:API pull), choose block conversion mode, status policy, remote media download opt-in, and legacy 301 generation.
2. **Mapping**: Map each detected source type to either a CMS `Page` or a `CustomContentEntry` content type, and configure taxonomy mappings and conflict mode (`upsert` / `create`).
3. **Dry-Run Preview**: Zero database writes. Reviews counts, route collisions, `CustomContentEntryValidator` errors, sample converted block output, and planned 301 redirects.
4. **Execution & History**: Enqueues a DAG `BatchJob` (Taxonomies → Terms; Media in parallel → Content → Redirects) with live progress polling and cancellation.

### CLI Commands

```bash
# List registered drivers
php bin/console iikiti:import:drivers

# Dry-run preview
php bin/console iikiti:import:run wordpress_wxr \
  --site=1 --actor=admin --source=/path/to/export.zip --dry-run --create-redirects

# Execute a live Drupal JSON:API pull using Bearer token from environment
export DRUPAL_TOKEN="..."
php bin/console iikiti:import:run drupal \
  --site=1 --actor=admin --source=https://legacy.example.com \
  --endpoint=/jsonapi/node/article --auth-bearer-env=DRUPAL_TOKEN \
  --download-media --create-redirects

# Prune expired staging directories and stale credentials
php bin/console iikiti:import:prune
```

## Security & Operational Notes

- **SSRF Protection**: Remote pulls and opt-in media downloads are validated via `ImportUrlValidator` (HTTPS-only by default, standard port, no credentials/localhost/private/reserved/CGNAT IPs) and executed via Symfony's `NoPrivateNetworkHttpClient` with `max_redirects: 0` and streaming byte caps.
- **Credential Hygiene**: Remote auth headers are encrypted via `TransferCredentialKeyring` in `import_run_credentials` (registered with `ApplicationKeyRotatorInterface`) with AAD bound to `(siteId, runId)` and wiped on any terminal `BatchJobFinishedEvent`.
- **Retry-Safe Cleanup**: Staging files are deleted immediately on `completed` or `cancelled`, and retained on `failed` / `completed_with_errors` until `expires_at` (`iikiti:import:prune`) so `BatchManager::retryFailed()` works cleanly.
- **Audit Logging**: Emits `import_run_staged`, `import_run_previewed`, `import_run_started`, `import_run_completed`, `import_run_cancelled`, and `import_run_pruned` via `AuditRecorder`.
