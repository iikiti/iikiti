# Plugin Management (CLI and API)

Plugins are installed, updated and removed through an administrative interface
(CLI and REST API). All operations are admin-only and should be performed by an
administrator or an administrative AI acting on their behalf.

## CLI commands

All commands live under the `iikiti:plugin` namespace.

```
iikiti:plugin:list                         List installed plugins and active sites
iikiti:plugin:install {slug} [--force-conflicts] Download and install from the store
iikiti:plugin:update [slug] [--dry-run] [--force-conflicts] Check for and apply updates
iikiti:plugin:remove {slug} [--force]      Uninstall a plugin
iikiti:plugin:enable {slug} [--force-conflicts] Enable for sites (default: all)
iikiti:plugin:disable {slug}               Disable for sites (default: all)
iikiti:plugin:verify {slug}                Verify manifest, bundle class and link
iikiti:plugin:configure {slug}             Read/update per-site configuration
iikiti:plugin:migrate                      Migrate legacy extensions config keys
iikiti:plugin:make [slug]                  Scaffold a new plugin (dev/test only; local CLI, no HTTP API)
```

Site scope options (where applicable): `--site=ID` (repeatable) and
`--all-sites` (default). Install/update accept `--plugin-version`, `--store`,
`--force-conflicts` and, for updates, `--dry-run`.

Plugin commands call the administrative Business API using an explicit user
API credential. Set `INTERNAL_API_TOKEN` to an administrator's API token and
configure `INTERNAL_API_BASE_URL` for the API origin. The token is sent as the
user credential; plugin commands do not access plugin storage or site records
directly. All commands accept optional `--site-host=HOST` context when the
internal API origin does not resolve to the desired site; `--site=ID` remains
the target site selector for scoped operations.

API user tokens use the `v2_` prefix. Tokens issued before the boundary upgrade
are rejected and must be replaced after completing the normal login/MFA flow.

Examples:

```bash
# Install the latest version and enable it on every site
php bin/console iikiti:plugin:install acme-blog

# Enable on two specific sites only
php bin/console iikiti:plugin:enable acme-blog --site=12 --site=15

# Preview updates without applying
php bin/console iikiti:plugin:update --dry-run
```

> Enabling, disabling, installing or removing a plugin changes which bundles are
> registered, so the container is rebuilt. Batch operations rebuild once at the
> end.

## REST API

Admin-only (`ROLE_ADMIN`). All routes are under `/api/admin/plugins`.

> **Delegated site-scoped exception:** First-party bundled `iikiti-content-optimization` also exposes `PUT /api/site/{siteId}/content-optimization/activation` so `ROLE_SITE_MANAGER` users can enable or disable Content Optimization on their assigned Site. State transitions still route through `PluginLifecycleHandler::activate()` / `deactivate()`, dispatching plugin lifecycle events and recording `enabled_plugin` / `disabled_plugin` audit entries.

| Method | Endpoint | Action |
|--------|----------|--------|
| GET | `/api/admin/plugins` | List installed plugins |
| GET | `/api/admin/plugins/{slug}` | Plugin details |
| GET | `/api/admin/plugins/marketplace` | Browse/search merged remote + local plugin & theme catalog |
| GET | `/api/admin/plugins/marketplace/{slug}` | Marketplace item details |
| POST | `/api/admin/plugins/preview` | Download, verify, and preview permissions, privacy, outbound channels, audit actions, conflicts, and dry-run DB migration SQL |
| POST | `/api/admin/plugins/install` | Install a plugin (supports `expectedChecksum` TOCTOU guard and automatic rollback on container rebuild failure) |
| POST | `/api/admin/plugins/update` | Update a plugin |
| POST | `/api/admin/plugins/remove` | Uninstall a plugin |
| POST | `/api/admin/plugins/enable` | Enable a plugin |
| POST | `/api/admin/plugins/disable` | Disable a plugin |
| POST | `/api/admin/plugins/verify` | Verify a plugin |
| POST | `/api/admin/plugins/configure` | Read/update per-site plugin configuration |
| POST | `/api/admin/plugins/migrate-configuration` | Migrate legacy site configuration keys |
| POST | `/api/admin/plugins/external/upload` | Stage and preview a custom `.zip` plugin archive |
| POST | `/api/admin/plugins/external/preview` | Preview an external Git repository or staged archive |
| POST | `/api/admin/plugins/external/install` | Install an external plugin (requires `acknowledgeSecurityWarning: true`) |
| GET/PUT | `/api/admin/plugins/external/{slug}` | Read/update external tracking settings and credentials |
| POST | `/api/admin/plugins/external/{slug}/check-update` | Check a single external plugin for updates |
| POST | `/api/admin/plugins/external/check-updates` | Check all tracked external plugins for updates |

Command body:

```json
{
  "slug": "acme-blog",
  "version": "1.2.0",
  "sites": ["12", "15"],
  "storeUrl": null,
  "dryRun": false
}
```

`sites` is a list of site ids; an empty list means **all sites**. Management
requests also accept `forceConflicts` (default `false`) to deliberately enable
or update despite declared action conflicts. Without it, activation fails with
HTTP `409 Conflict`; `X-Plugin-Action-Conflicts` contains a JSON list of
`{site, plugin, action}` records, limited to 32 entries. If the list is longer,
`X-Plugin-Action-Conflicts-Truncated: true` is included. Enabling several sites
preflights the entire selection and changes none when any selected site
conflicts. A deliberate override is recorded through the audit log. Installing
without activation remains allowed. The `/api/admin/plugins` read model exposes
each installed manifest's `actions` claims and `actionConflicts` IDs.

The response echoes `success`, `message` and a `result` payload (`activationMode`,
`scope`, and `builtIn` flags are exposed on `/api/admin/plugins` responses, and
public plugin ES module/stylesheet assets under `public/` are served from
`/plugin-assets/{slug}/{path}`). Failures return
a non-200 status (`404` when the plugin is not installed, `409` for declared
action conflicts, `422` for state/security/store errors) with the message in the
error body, so clients can detect failed operations.

Install additionally accepts `activate` (default `true`) to install without
enabling the plugin. Configuration requests accept `slug`, optional `siteId`,
repeatable `set` values in `key=value` form, and `unset` keys. A read with no
site id returns an empty configuration; writes require a site id. The migration
operation merges `extensions` into `plugins` per site, with existing `plugins`
values taking precedence, then removes the legacy key.

## Configuration

Environment variables (see `.env`):

| Variable | Purpose |
|----------|---------|
| `PLUGIN_STORE_URL` | Store base URL (default `https://store.iikiti.com`) |
| `PLUGIN_ALLOW_NON_APPROVED` | Allow non-published plugin states (non-prod only) |
| `PLUGIN_ALLOW_THIRD_PARTY_UPDATES` | Allow third-party store URLs (non-prod only) |
| `PLUGIN_STORE_PUBLIC_KEY` | Ed25519 public key (base64) for signature checks |

Parameters are defined in `config/packages/plugins.yaml`.

## Store API (consumed by the CMS)

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/v1/plugins/{slug}/{version}/download` | Package metadata, checksum, signature and state |
| GET | `/api/v1/plugins/{slug}/updates?current={v}` | Latest version, if any |

## Audit recording (`AuditRecorder`)

Plugins must record changes through `iikiti\CMS\Audit\AuditRecorder`, never by
writing `AuditLogEntry` rows directly. Every recorded change requires a
human-readable summary; an empty summary throws `\InvalidArgumentException`.

```php
use iikiti\CMS\Audit\AuditRecorder;

final class Importer
{
    public function __construct(private readonly AuditRecorder $recorder) {}

    public function import(Page $page): void
    {
        // ... persist changes ...
        $this->recorder->record(
            summary: sprintf('Imported page "%s"', $page->getName()),
            action: 'created',
            objectType: 'Page',
            objectId: $page->getId(),
            details: ['source' => 'csv-import'],
        );
    }
}
```

- `record()` inside an open event becomes a sub-event; outside one it is its own
  top-level entry. Optional named parameters `siteId:`, `actorType:` (`'user'` or
  `'system'`), and `flush:` are supported.
- `recordTableAction()` records domain-level actions on registered non-`DbObject`
  tables with automatic sensitive-column redaction and non-numeric `record_key`
  handling.
- `openEvent()` / `closeEvent()` group several changes under one top-level entry
  (for example a login). The event is stored only if it has at least one
  sub-event.
- **Mandatory action registration:** Actions must be either a core action in
  `AuditLogEntry::ACTIONS` or a custom plugin action matching
  `^[a-z][a-z0-9_]{1,31}$` registered via `iikiti\CMS\Audit\AuditActionProviderInterface`.
  In `dev`/`test`, `AuditRecorder` throws `\InvalidArgumentException` for invalid
  or unregistered actions; in `prod`, it logs a warning and sanitizes/truncates
  safely to `<= 32` characters.
- **Requirement for auditable plugins:** Any plugin performing auditable actions
  (state mutations, config changes, security/auth events, exports/imports,
  destructive CLI/batch jobs, or external side effects) MUST use `AuditRecorder`.
  Direct use of `AuditLogger` or `AuditLogEntry` outside `src/Audit/` is
  prohibited and enforced by PHPStan and `tests/Audit/AuditComplianceTest.php`.

The request or command as a whole is recorded automatically as a top-level
event by `AuditRequestListener`, so plugin changes made during a web request
appear grouped under that request.


## Translation Job Providers

Plugins that fulfil translation requests implement `iikiti\CMS\Content\Translation\TranslationJobProviderInterface` (autoconfigured tag `iikiti.translation_job_provider`). Core persists `TranslationJob` records and dispatches `iikiti\CMS\Message\TranslationJobCreatedMessage` after commit. See `docs/bulk-content-operations.md`.

## Category Metadata, Conflicts & Warnings

- **`GET /api/admin/plugins` & `GET /api/admin/plugins/{slug}` (`PluginInfo`)**:
  - `primaryCategory` (`string`): Required dot-delimited primary category (e.g. `ecommerce.payment.stripe`).
  - `secondaryCategories` (`list<string>`): Optional list of secondary feature categories.
  - `category` (`string`): Top-level facet derived from the first dot-segment of `primaryCategory`.
  - `categoryWarnings` (`list<object>`): Installed plugins overlapping this plugin's secondary/primary categories (`{ plugin, pluginName, category, candidateRole, existingRole }`).
- **`POST /api/admin/plugins/preview`**:
  - Returns `primaryCategoryConflict` (`object|null`) and `categoryWarnings` (`list<object>`) across `install`, `update`, and `enable` modes.
- **`POST /api/admin/plugins/install`, `update`, `enable`**:
  - Returns HTTP `409 Conflict` with header `X-Plugin-Primary-Category-Conflict` (JSON payload `{ candidate, category, primaryCategory, plugin, pluginName }`) when another installed plugin already owns the candidate's `primary_category`. This cannot be overridden with `forceConflicts: true`.
  - On success, `result.categoryWarnings` lists any secondary category overlaps.

## Service Workers

Plugins that need to run code inside the single root-scoped Service Worker (`/sw.js`) implement `iikiti\CMS\ServiceWorker\ServiceWorkerScriptContributorInterface` instead of registering their own worker script. See [`service-workers.md`](service-workers.md).
