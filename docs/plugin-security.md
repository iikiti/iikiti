# Plugin Security Model

The plugin subsystem is a supply-chain boundary. This document describes how the
CMS protects the host site and what is delegated to the store.

> **Scope:** automated and manual code review is performed by the **iikiti
> store**, not the CMS. The CMS enforces the store's review outcome through the
> plugin `state` field.

## Trust model

1. **Core-bundled plugins.** First-party plugins shipped under the repository's
   `plugins/` directory are part of the application release and are validated
   and loaded from that trusted source. Do not place third-party packages there.
2. **Store review (out of scope here).** The store reviews submitted plugins
   (automated SAST and/or manual review), signs approved packages and publishes
   them.
3. **CMS enforcement.** The CMS verifies integrity, authenticity, namespace
   rules and review state at download **and** at activation/update/install — a
   manually placed plugin defaults to `pending_review` — so the documented
   production guarantee cannot be bypassed. Manage locally placed plugins with
   `PLUGIN_ALLOW_NON_APPROVED` in non-prod before enabling them.

## Plugin review states

The store returns a `state` for every version. The CMS policy is:

| State | Policy |
|-------|--------|
| `published` | Allowed in all environments |
| `pending_review` | Blocked |
| `testing` | Allowed only with `PLUGIN_ALLOW_NON_APPROVED=true` in non-prod |
| `development` | Allowed only with `PLUGIN_ALLOW_NON_APPROVED=true` in non-prod |
| `rejected` | Always blocked |

Production servers (`APP_ENV=prod`) never install non-`published` plugins, even
when the override is set.

## Supply-chain controls

| Control | Mechanism |
|---------|-----------|
| Integrity | SHA-256 checksum verification of the downloaded package (always) |
| Authenticity | Ed25519 signature verification over the package bytes |
| Namespace | `iikiti\` vendor prefix is reserved for core-bundled and signed first-party plugins; third-party plugins are rejected if they use it |
| Path safety | Activation symlinks must resolve inside `cms/extensions/installed/` |
| Archive safety | Zip entries with `..`, absolute or drive-letter paths are rejected (zip-slip) |
| Source policy | Third-party store URLs are refused on production and unless explicitly allowed |

A package that is signed but has no configured public key, or that is unsigned
when signatures are required, is rejected and deleted from the cache.

Firewall rule packs are a separate data supply-chain boundary. Core/plugin
sources are fixed HTTPS providers with pinned Ed25519 keys; pack envelopes bind
the source, version, format, checksum, and exact payload bytes. A pack is
converted and validated atomically before activation. SecLang is not executed
as code, unsupported constructs reject the complete pack, and arbitrary URLs or
unsigned site-provided rulesets are not accepted. See
[`security-firewall.md`](security-firewall.md) for the envelope and conversion
contract.

## Runtime isolation

Plugins run in the same PHP process as the CMS (required for Symfony bundle
integration). Consequently:

- Plugin services must declare their permissions in `plugin.json`.
- Plugin API endpoints are protected by the standard Symfony security layer.
- Plugin permissions are additive; a plugin cannot grant itself more than it
  declares.
- A plugin that fails validation during boot is skipped and recorded under the
  `iikiti.plugins.errors` container parameter instead of taking down the site.

## Third-party stores

Third-party stores are *reskinned* frontends over the iikiti store
infrastructure. They may host exclusive plugins, but all packages are reviewed,
signed and distributed through the iikiti store. Third-party store URLs are
development/testing only and are blocked on production.

## Audit

Install/update/remove operations are recorded in the `plugin_registry` table
(see `migrations/`), and lifecycle events are dispatched under the
`iikiti.plugin.*` namespace for logging and monitoring.

**Mandatory plugin audit requirement:** Every plugin that performs auditable
actions (administrative or state mutations, configuration changes,
authentication/authorization events, exports/imports, destructive CLI/batch
operations, or external side effects) MUST record them through
`iikiti\CMS\Audit\AuditRecorder` and register any custom action identifiers via
`iikiti\CMS\Audit\AuditActionProviderInterface` (`^[a-z][a-z0-9_]{1,31}$`).
Plugins MUST NOT inject `AuditLogger` or instantiate `AuditLogEntry` directly,
and any `TableProviderInterface` declaring tables with secret/credential columns
MUST mark those columns `sensitive: true`. Compliance is enforced by PHPStan
rules and `tests/Audit/AuditComplianceTest.php`.


## Mandatory Plugin Consent Compliance

Any plugin that sets non-necessary cookies, uses browser storage (`localStorage`/`sessionStorage`), loads third-party scripts, or renders external embeds MUST:
1. Declare its privacy metadata in `plugin.json` (`privacy` block) and/or implement `iikiti\CMS\Consent\ConsentDeclarationProviderInterface`.
2. Gate server-side tracking/webhooks via `iikiti\CMS\Consent\ConsentGateInterface`.
3. Wrap third-party embeds via `iikiti\CMS\Consent\EmbedConsentGateInterface` (strictly after any oEmbed caching) or `iikiti_consent_embed()` in Twig.

Enforced by `NoUndeclaredPluginCookieRule` (PHPStan) and `tests/Consent/ConsentComplianceTest.php`.

## External & Custom Plugins (Outside the Store)

Operators can explicitly opt into installing unmonitored custom-built or third-party plugins via Git repositories or direct ZIP archive uploads by setting `PLUGIN_ALLOW_EXTERNAL_SOURCES=true`. External plugins are marked `PluginState::UnverifiedExternal`, never bypass reserved `iikiti\` namespace checks or archive safety checks, store private credentials encrypted via `SecretsApi`, and require Global Admin, Sudo Mode, `expectedChecksum` TOCTOU verification, and explicit acknowledgement of the unmonitored security warning on every install and update. See [`external-plugins.md`](external-plugins.md).

## Global-Admin Authorization & Download SSRF Protection

- **Global-Admin Enforcement:** All `/api/admin/plugins/*` lifecycle operations (`install`, `update`, `remove`, `enable`, `disable`, `verify`, `preview`), `/api/admin/plugins/marketplace*`, and `/api/admin/plugins/migrate-configuration` require a **global administrator** (`SiteAccessPolicy::isGlobalAdmin()`, which inspects `getGlobalRoles()` only—site-scoped `ROLE_ADMIN` or `ROLE_SUPER_ADMIN` grants are rejected with HTTP `403`). Per-site `/api/admin/plugins/configure` requires `SiteAccessPolicy::canManageSite()` for the target `siteId`.
- **Verified Pre-Install Preview & TOCTOU Protection:** `POST /api/admin/plugins/preview` downloads and verifies the package (SHA-256 checksum, Ed25519 signature, review state, zip safety, and manifest validation) in a temporary staging directory, computes `expectedChecksum` directly from the verified archive bytes, runs Doctrine Migrations in `dryRun` mode to surface exact SQL statements, and cleans up staging in `finally`. Confirming install/update with `expectedChecksum` rejects any archive mismatch with HTTP `422`.
- **Automatic Container-Rebuild Rollback:** If `PluginContainerRebuilder` is enabled (`PLUGIN_AUTO_REBUILD=true`) and `cache:clear` fails after `install`, `update`, or `enable`, `PluginManager` automatically rolls back files, activation symlinks, site/application configuration, and newly executed fresh-install migrations (preserving upgrade migrations on `update` to avoid data loss), runs a recovery container rebuild, records a `plugin_rollback` audit entry, and returns a structured HTTP `422` rollback payload.
- **Store & Download URL Validation:** `PluginProcessor` validates `storeUrl` via `PluginDownloader::resolveSource()` before downloading. `PluginDownloader::downloadFile()` wraps outbound requests in `NoPrivateNetworkHttpClient`, validates every URL via `UriHelper::parseAbsoluteAuthorityUrl()` (HTTPS-only in `prod`, no embedded credentials), enforces an allow-list of the configured `PLUGIN_STORE_URL` host plus `PLUGIN_ALLOWED_DOWNLOAD_HOSTS` (CSV), and manually follows up to 3 redirects with full per-hop re-validation.

## Per-Plugin Composer & JS Package Supply-Chain Controls

- **Trust Gate:** `composer_require` and `npm_require` are allowed for `BuiltIn` and `IikitiStore` plugins by default. Third-party/manual plugins require explicit opt-in via `PLUGIN_ALLOW_THIRD_PARTY_COMPOSER=true` / `PLUGIN_ALLOW_THIRD_PARTY_NPM=true`.
- **Strict Validation:** Package names must match strict Composer/npm regexes; unstable/wildcard/URL/VCS constraints (`dev-*`, `*`, `latest`, `file:`, `git+`, tarballs) and core/platform overrides (`php`, `ext-*`, `iikiti/cms`) are rejected.
- **Execution Hardening:** Composer runs Packagist-only with `--no-scripts --no-plugins --no-dev`, `allow-plugins: false`, `secure-http: true`, and `audit.block-insecure: true`. Bun/npm runs with `--ignore-scripts` and a generated `cms/extensions/.npmrc` pinning `registry=https://registry.npmjs.org/`.
