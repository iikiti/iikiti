# Enterprise SSO (`iikiti-sso-oidc`)

`iikiti-sso-oidc` provides Enterprise Single Sign-On for both **OpenID Connect (OIDC)** and **SAML 2.0**, scoped per-site (`site_id > 0`) with optional global (`site_id = 0`) providers.

## Public Authentication Endpoints (`firewall: 'main'`)
- `GET /api/auth/sso/{slug}/login` — initiates OIDC Authorization Code + PKCE (`S256`) or SAML 2.0 SP-initiated `AuthnRequest`.
- `GET /api/auth/sso/oidc/{slug}/callback` — OIDC callback verified by `SsoAuthenticator`.
- `POST /api/auth/sso/saml/{slug}/acs` — SAML 2.0 Assertion Consumer Service verified by `SsoAuthenticator`.
- `GET /api/auth/sso/saml/{slug}/metadata` — SAML 2.0 Service Provider metadata XML.

## Admin Management API (`ROLE_SITE_MANAGER` / `ROLE_ADMIN` + Sudo Mode)
- `GET /api/admin/sso/providers`
- `POST /api/admin/sso/providers`
- `PATCH /api/admin/sso/providers/{id}`
- `DELETE /api/admin/sso/providers/{id}`
- `POST /api/admin/sso/providers/{id}/test-discovery`
- `GET /api/admin/sso/providers/{id}/identities`
- `DELETE /api/admin/sso/identities/{id}`

## Enterprise Intranet Configuration
Outbound OIDC discovery and JWKS requests enforce HTTPS and block private/loopback/metadata IP ranges by default. For on-premises IdPs (Keycloak, ADFS, Authentik) hosted on private RFC1918 networks:
- `IIKITI_SSO_INTERNAL_HOSTS=idp.corp.internal,keycloak.local` — explicit comma-separated host allowlist.
- `IIKITI_SSO_ALLOW_PRIVATE_NETWORKS=1` — allow RFC1918 private networks (link-local/metadata `169.254.0.0/16` remains blocked).

## Provisioning, Group-to-Role Sync & Local MFA
- **Account resolution**: matches `(provider_id, external_subject)` first; optionally auto-links by verified email (`allowEmailAutoLink`, failing closed on ambiguity); optionally JIT-provisions a passwordless `User` (`allowJitProvisioning`).
- **Reconciled role sync**: tracks SSO-granted roles per site in `sso_user_identities.managed_roles`, adding/removing only SSO-managed roles on login while preserving manually granted roles. Site-scoped providers cannot assign global roles, and `ROLE_SYSTEM` / `ROLE_SUPER_ADMIN` require a global provider with `allowPrivilegedRoleMapping` enabled by a `ROLE_SUPER_ADMIN`.
- **Reconciled `UserGroup` sync & Intranet auto-redirect**: `SsoProvider` supports `groupMappings` (`[{ idpGroup, targetGroupId }]`) and `defaultGroupIds` reconciled by `SsoGroupSynchronizer` into `user_group_memberships` (`source_key = 'sso:<provider_id>'`), preserving manual memberships and purging SSO memberships on provider deletion. `SsoIntranetRedirectProvider` integrates with Site Intranet Mode (`autoRedirectSso` + `defaultSsoProviderSlug`). See [`intranet.md`](intranet.md).
- **Local MFA**: controlled per provider via `mfaBypassMode` (`never`, `when_idp_asserts_mfa`, or `always`).
- **SAML 2.0 replay & `SameSite` safety**: pending `AuthnRequest` IDs are stored in `cache.app` (surviving cross-site IdP `POST`s under `SameSite=Lax`/`Strict`), and verified `AssertionID`s are recorded in `sso_replay_assertions` (pruned via `php bin/console iikiti:sso:prune-replays`).
- **SCIM 2.0 linkage (`iikiti-sso-scim`)**: `SsoUserProvisioner` consults tagged `SsoProvisioningPolicyInterface` policies before email auto-link/JIT. When an `SsoProvider` is bound to an enabled SCIM client, JIT provisioning is refused and SCIM-managed users are linked by `externalId` or verified email. `SsoAuthenticator` verifies `$user->isActive()` before running role/group sync or recording `sso_login_succeeded`. See [`scim-provisioning.md`](scim-provisioning.md).
