# External & Custom Plugins (Git & Direct ZIP Upload)

> [!CAUTION]
> **Unmonitored Supply-Chain Boundary:** External and custom plugins are **not
> reviewed or monitored by iikiti** for safety, security, or compatibility.
> Plugins execute inside the CMS PHP process with full application privileges.
> Only install or update an external plugin if you trust the publisher and will
> actively monitor the repository yourself.

## Enabling External Plugin Sources

External plugin installation is **disabled by default** in all environments.
Operators must explicitly opt in:

```dotenv
PLUGIN_ALLOW_EXTERNAL_SOURCES=true

# Optional: restrict Git remotes & release API requests to specific hostnames (CSV)
# Recommended in production / restricted environments to mitigate DNS-rebinding risk.
PLUGIN_ALLOWED_GIT_HOSTS=github.com,gitlab.example.com
```

### Invariants Never Relaxed for External Plugins
- Reserved `iikiti\` vendor namespaces are always rejected.
- `composer_require` and `npm_require` remain blocked unless `PLUGIN_ALLOW_THIRD_PARTY_COMPOSER=true` / `PLUGIN_ALLOW_THIRD_PARTY_NPM=true` (and wired into `PluginManager` extraction).
- Archive path safety (no zip-slip `..`, no absolute paths, no symlinks, max 5,000 entries, max 100 MiB uncompressed) and primary category exclusivity remain enforced.
- Every install and update requires **Global Admin**, **Sudo Mode**, `expectedChecksum` TOCTOU verification, and explicit acknowledgement of the security warning (`acknowledgeSecurityWarning: true` / `--accept-unverified-risk`).

## Providers

### 1. Git Repository Provider (`git`)
Supports public and private repositories on **GitHub**, **GitLab**, **Bitbucket**, **Gitea/Forgejo**, and any generic Git host over HTTPS or SSH.

- **Tracking Modes**:
  - `tag`: Tracks SemVer Git tags (`v1.2.3` / `1.2.3`), with optional `trackedRef` tag prefix (e.g. `my-plugin/v`).
  - `release`: Queries GitHub, GitLab, or Gitea/Forgejo releases APIs (skips drafts and prereleases unless enabled). Not available on Bitbucket/generic Git hosts (use `tag` or `branch`).
  - `branch`: Tracks a branch HEAD commit SHA (defaults to `main`).
- **Version Policies**:
  - `all`: Accept all updates including major version bumps (`1.2.3 → 2.0.0`).
  - `exclude_major` *(default)*: Accept minor and patch updates within the current major version (`1.2.3 → 1.9.0`; reports `2.0.0` as excluded).
  - `patch_only`: Accept patch updates only (`1.2.3 → 1.2.9`).
  - `pinned`: No automatic update candidates; update only when specifying an explicit ref.
  - Pre-1.0 versions (`0.y.z`) follow SemVer caret/tilde rules (`exclude_major` and `patch_only` restrict to `0.y.*`).
- **Private Repository Authentication**:
  - **HTTPS Token / PAT**: Sent via host-scoped `GIT_CONFIG_KEY_0=http.<scheme>://<host>[:port].extraHeader` with `http.followRedirects=false` (never written to disk or process argv).
  - **SSH Deploy Key**: Written transiently to a `0700`/`0600` temp file with `escapeshellarg()` quoting and zero-overwritten before deletion. Provide `sshKnownHosts` to pin explicitly, or let initial TOFU install learn and pin the host key onto `external_plugin_sources.ssh_known_hosts`.
  - All credentials are stored encrypted via `SecretsApi` on the global `Application` object (`plugin.external.<slug>.credentials`) and deleted automatically when the plugin is removed.

### 2. Direct ZIP Archive Upload Provider (`archive_upload`)
Upload custom-built `.zip` packages (max 50 MiB, verified `PK\x03\x04` magic bytes, root `plugin.json` required) through `/api/admin/plugins/external/upload`, Admin UI, or `iikiti:plugin:install --archive=<path>`. Uploads are staged for 30 minutes per administrator, previewed with full dry-run migration SQL and security checks, and removed after install or expiration.

## CLI Workflow

```bash
# Install from a public Git repo tracking SemVer tags (excluding major updates)
php bin/console iikiti:plugin:install \
  --git=https://github.com/acme/my-plugin.git \
  --git-mode=tag \
  --version-policy=exclude_major \
  --accept-unverified-risk

# Install from a private repo using a token env var (never passed as a raw flag)
MY_GIT_TOKEN=ghp_xxx php bin/console iikiti:plugin:install \
  --git=https://github.com/acme/private-plugin.git \
  --git-mode=release \
  --git-token-env=MY_GIT_TOKEN \
  --accept-unverified-risk

# Install from a custom ZIP archive
php bin/console iikiti:plugin:install \
  --archive=./dist/my-plugin.zip \
  --accept-unverified-risk

# Check all tracked external plugins for updates
php bin/console iikiti:plugin:external:check

# Reconfigure tracking mode / version policy
php bin/console iikiti:plugin:external:configure my-plugin \
  --version-policy=patch_only
```

## REST API

All endpoints require Global Admin (`ROLE_ADMIN` + `SiteAccessPolicy::isGlobalAdmin()`); mutating/credential endpoints also enforce `SudoModeGuard`:

- `GET /api/admin/plugins/external/config` — Returns `externalSourcesEnabled` and canonical warning metadata.
- `POST /api/admin/plugins/external/upload` — Stage & statically preview a `.zip` archive (`mode=install|update`).
- `POST /api/admin/plugins/external/preview` — Statically preview a Git repo or staged archive (never executes untrusted PHP).
- `POST /api/admin/plugins/external/install` — Install or update (`mode: "install"|"update"`; requires `acknowledgeSecurityWarning: true` and non-empty `expectedChecksum`).
- `GET /api/admin/plugins/external/{slug}` — Read tracking config and update status (never returns secrets).
- `PUT /api/admin/plugins/external/{slug}` — Update tracking mode, ref, version policy, or rotate/clear credentials.
- `POST /api/admin/plugins/external/{slug}/check-update` & `POST /api/admin/plugins/external/check-updates` — On-demand update checks.

## Background Update Checks & Visual Pipelines

- **Scheduled Task**: `external_plugin_update_check` (`global`, non-overlapping) checks tracked external plugins for updates and prunes expired staged uploads. Updates are **never auto-applied**.
- **Visual Pipeline Trigger**: `core.plugin.external_update_available` fires asynchronously via `AsyncPipelineDispatcher` whenever a newly available update is detected (safe `core.record` payload with `slug`, `currentVersion`, `availableVersion`, `availableRef`, `provider`, `repoUrl`, and `blockedMajorVersion`).
- **Audit Actions**: `external_plugin_installed`, `external_plugin_updated`, `external_plugin_source_updated`, `external_plugin_update_checked`.
