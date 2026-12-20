# SCIM 2.0 Automated User & Group Provisioning (`iikiti-sso-scim`)

`iikiti-sso-scim` is an opt-in companion plugin to `iikiti-sso-oidc` that implements RFC 7643/7644 SCIM 2.0 automated user and group provisioning under `/api/scim/v2/*` with immediate session and API token revocation on deactivation.

## Activation & Dependencies

- **Slug:** `iikiti-sso-scim` (`activation_mode: opt_in`, `scope: both`)
- **Dependency:** `iikiti-sso-oidc` (`^1.0`) — required for optional `SsoProvider` binding, `SsoUserIdentity` pre-linking, and the `SsoProvisioningPolicyInterface` hook. Binding an individual SCIM client to an SSO provider is optional.
- **Privacy & Outbound Registry:** SCIM is strictly inbound; it sets no cookies, uses no browser storage, loads no third-party scripts, and registers no outbound channels.

## SCIM Endpoints (`/api/scim/v2`)

All endpoints require `Authorization: Bearer scim1_<token>` (session cookies and `X-AUTH-TOKEN` do not grant SCIM access) and return `application/scim+json`.

| Endpoint | Support |
|---|---|
| `GET /ServiceProviderConfig`, `/ResourceTypes`, `/Schemas` | Static discovery (authenticated). Advertises `patch: true`, `filter: true (maxResults: 200)`, `bulk: true (maxOperations: 200, maxPayloadSize: 2097152)`, `etag: true`. |
| `GET/POST /Users`, `GET/PUT/PATCH/DELETE /Users/{id}` | Core User schema + Enterprise User extension (stored in `attributes`). `password` is rejected with `400 mutability`. |
| `GET/POST /Groups`, `GET/PUT/PATCH/DELETE /Groups/{id}` | Syncs to `UserGroup` (`source_key = 'scim:<client_id>'`). Supports `excludedAttributes=members` and `members[value eq "..."]` PATCH paths. |
| `POST /Bulk` | RFC 7644 §3.7 bulk operations with topological `bulkId:<id>` resolution, `failOnErrors`, per-operation `version` (`If-Match`), and per-operation rate limiting. |

## Global vs. Site-Scoped Clients

- **Global clients (`site_id = 0`):** Managed by `ROLE_SUPER_ADMIN` (+ Sudo Mode). `active: false` and `DELETE` call `UserDeactivationService::deactivate()`, immediately disabling the account, bumping `credentials_version`, and revoking all API tokens. `DELETE` is a soft deprovision (removes SCIM-owned memberships/roles and keeps the `User` row for authorship/audit history).
- **Site clients (`site_id > 0`):** Managed by `ROLE_SITE_MANAGER` / `ROLE_ADMIN` of that site (+ Sudo Mode). Requests are pinned to the client's site (mismatching host returns `403`). `active: false` and `DELETE` strip site-N managed roles and `scim:<client_id>` memberships and call `revokeSessions()`, without globally disabling the user. Site clients cannot reactivate a globally deactivated account, and can only adopt or mutate identity attributes of site-confined users (matched by email only).

## Roles Attribute Mapping & Guardrails

- Configure `defaultRoles` and `roleMappings` (`[{ scimValue, targetRole, scope: "site"|"global", siteId? }]`) per client.
- When saving a client, every configured role is checked against the acting administrator's own reachable roles via `RoleHierarchyInterface` (returns `403` on escalation).
- `ROLE_SUPER_ADMIN` and `ROLE_SYSTEM` require a global client with `allowPrivilegedRoleMapping` enabled by a `ROLE_SUPER_ADMIN`.
- Any managed-role reduction explicitly calls `UserDeactivationService::revokeSessions()` after commit.

## IdP Setup Notes

- **Okta:** Configure SCIM 2.0 with Base URL `https://<host>/api/scim/v2`, Authentication Mode `HTTP Header` (`Bearer scim1_...`). Recommended `ssoLinkMode`: `external_id`.
- **Microsoft Entra ID:** Configure Enterprise Application Provisioning with Tenant URL `https://<host>/api/scim/v2` and Secret Token `scim1_...`. Because Entra's OIDC `sub` is pairwise per app, use `ssoLinkMode: none` (verified email matching among SCIM-managed users).
- **Google Workspace:** Google Workspace offers automated user provisioning with **custom SCIM 2.0 profiles** (Bearer token auth) as a **beta feature** on custom SAML apps. If the beta is not enabled for your Google tenant, continue using `iikiti-sso-oidc` SSO + JIT + group sync.

## Admin API & Break-Glass CLI

- Admin API (`ROLE_SITE_MANAGER` / `ROLE_SUPER_ADMIN` + Sudo Mode):
  - `GET|POST /api/admin/scim/clients`
  - `PATCH|DELETE /api/admin/scim/clients/{id}`
  - `POST /api/admin/scim/clients/{id}/rotate-token` (supports `revokePrevious: true` for immediate compromise revocation, or a 24 h grace window)
  - `GET /api/admin/scim/clients/{id}/resources`
  - `PUT /api/admin/scim/clients/{id}/group-mappings`
- CLI: `php bin/console iikiti:scim:clients:list` and `php bin/console iikiti:scim:client:disable <id>`.
