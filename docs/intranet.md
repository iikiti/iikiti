# Intranet Features

iikiti CMS provides built-in Intranet capabilities spanning **normalized User Groups**, **Site Intranet Mode**, **hierarchical per-section/folder access control**, **SSO IdP group-to-UserGroup synchronization**, and **streaming Audit-Log Exports with SHA-256 integrity manifests**.

## 1. Site Intranet Mode

Each `Site` can configure an `intranet` block via `GET/PUT /api/admin/sites/{id}/intranet` (`ROLE_SITE_MANAGER` / `ROLE_ADMIN` + Sudo Mode):

```json
{
  "defaultAccessMode": "authenticated",
  "defaultAllowedGroupIds": [],
  "requireLoginRedirect": true,
  "autoRedirectSso": true,
  "defaultSsoProviderSlug": "okta-corp",
  "allowLocalLogin": false
}
```

- **`defaultAccessMode`**: `public` (default), `authenticated` (any fully authenticated user with MFA satisfied), or `restricted` (members of `defaultAllowedGroupIds`).
- **`autoRedirectSso` + `defaultSsoProviderSlug`**: Automatically routes unauthenticated HTML visitors to `/api/auth/sso/{slug}/login` (resolved via `IntranetLoginRedirectProviderInterface`), preserving their internal destination in `TargetPathStorage`.
- **`allowLocalLogin = false`**: Enforced server-side in `IntranetLocalLoginListener` (`CheckPassportEvent` on `PasswordCredentials`). Only global administrators (`ROLE_SUPER_ADMIN` / `ROLE_SYSTEM`) can use break-glass local password login, which is audited as `break_glass_login`.

## 2. Normalized User Groups & Membership Management

Group memberships are stored in `user_group_memberships (group_id, user_id, source_key)` where `source_key` is `'manual'` or `'sso:<provider_id>'`:

- **Admin API**:
  - `GET/POST/PUT/DELETE /api/admin/user-groups` (site-scoped for `ROLE_SITE_MANAGER`/`ROLE_ADMIN`; editing ACL `permissions` is restricted to `ROLE_SUPER_ADMIN`/`ROLE_SYSTEM`).
  - `GET/POST /api/admin/user-groups/{id}/members` and `DELETE /api/admin/user-groups/{id}/members/{userId}`.
- **SSO Group Sync (`iikiti-sso-oidc`)**:
  - `SsoProvider` supports `groupMappings` (`[{ idpGroup, targetGroupId }]`) and `defaultGroupIds`.
  - `SsoGroupSynchronizer` reconciles only `sso:<provider_id>` rows without touching manual memberships, and blocks cross-site, system, or ACL-bearing group escalation.

## 3. Hierarchical Per-Section & DAM Folder Access Control

- **Admin API**:
  - `GET/PUT /api/admin/pages/{id}/access`
  - `GET/PUT /api/admin/dam/folders/{id}/access`
  - Payload: `{ "mode": "inherit|public|authenticated|restricted", "allowedGroupIds": [1, 2] }`
- **Inheritance & Materialized Projection**:
  - `SectionAccessManager` maintains `section_effective_access` and `section_effective_access_groups` on rule updates, page moves (`PagePathManager`), and site default updates.
  - CLI rebuild: `php bin/console iikiti:access:rebuild-effective [--site=ID]`.
- **Unified Enforcement**:
  - HTML pages (`ObjectController`, `HomeController`), headless render API (`PublicPageRenderController`), API Platform (`SectionAccessPageExtension`), Query Loops (`ObjectsQuerySource`), DAM delivery (`DigitalAssetFileController` forcing `VISIBILITY_PRIVATE` + `X-Robots-Tag: noindex, nofollow`), PostgreSQL Full-Text & Semantic Search (`PostgreSQLSearchSqlHelper`), and XML Sitemaps (`PageRepository::findSitemapBatchForSite()`).

## 4. Audit-Log Filtering & Streaming Export

- **Admin API**: `GET /api/admin/audit-logs/export?format=ndjson|csv&bundle=1&from=...&to=...`
  - Requires `ROLE_ADMIN` + Sudo Mode, rate-limited (`audit_log_export`: 10/min), concurrency-locked, tenant-scoped by `site_id` for non-global admins, capped at 100,000 synchronous top-level rows, and audited as `audit_exported` (recording the SHA-256 digest).
  - Redacts sensitive `request_uri` query parameters and secret keys, and neutralizes CSV formula prefixes (`=`, `+`, `-`, `@`, `|`, `\t`, `\r`).
- **CLI**:
  ```bash
  php bin/console iikiti:audit:export \
    --format=ndjson \
    --from=2026-12-01T00:00:00Z \
    --output=/var/backups/audit.ndjson \
    --manifest=/var/backups/audit.manifest.json
  ```
