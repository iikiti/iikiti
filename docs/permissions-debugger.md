# Effective Permissions Debugger & Visual ACL Matrix

Core security diagnostics and read-only verification tooling located in `src/Security/Debug/`, `src/Security/Impersonation/`, and the Admin SPA screen **Permissions Debugger** (`#/security/permissions-debug`).

## Features

1. **Visual ACL Matrix (Read-Only)**:
   - Site-aware matrix showing every `Role` entity's effective permissions per object type with provenance badges: `Default`, `Custom`, `Inherited`, `Wildcard`, and `System *`.
   - Lists global and site-scoped `UserGroup` ACL rules with member counts and flags rules blocked at runtime by `PermissionChecker::GLOBAL_PROTECTED_OBJECT_TYPES` (`user`, `site`, `role`, `application`, `plugin`, `*`).
   - Supports optional user highlighting (direct roles, reachable roles, and group memberships with provenance sources such as `manual`, `sso:*`, `scim:*`).
   - Read-only by design with deep links to **Roles**, **User Groups**, and **Users** for edits.

2. **Read-Only "Explain Access" Simulator**:
   - Strictly side-effect-free trace engine (`AccessDecisionExplainer`) evaluating a target user (or anonymous `ROLE_NON_MEMBER`), site, object type, optional object ID, action, simulated auth state (`authenticated`, `recent_sudo`, `stale_sudo`, `mfa_pending`, `anonymous`), and optional Symfony voter attribute.
   - Traces all 9 authorization layers:
     1. Account Status (`UserAccountChecker`)
     2. MFA & Sudo Mode Gates (`MFAVoter`, `MfaAuthenticationGate`, `AuthenticatedVoter`)
     3. Role Hierarchy & Wildcard Expansion (`DynamicRoleHierarchy`, `RoleHierarchyInterface`)
     4. Role Permission Templates (`Role::can()`)
     5. UserGroup ACL Overrides & Membership Provenance (`UserGroup::can()`, site-scope & global-protected guards)
     6. Content & Site Isolation Policy (`ContentAccessPolicy`)
     7. Intranet & Section Access Inheritance (`SectionAccessManager`, `SectionAccessEvaluator`)
     8. Exclusive Editor Locks (read-only `EditorLockManager::findActiveLocksForTarget()` + `EditorLockAccessPolicy`)
     9. Symfony Security Voters (`unanimous`, `allow_if_all_abstain: false`)

3. **Time-Boxed, Audited, Read-Only "View As User" Impersonation**:
   - Restricted to global `ROLE_SUPER_ADMIN` with recent authentication (**Sudo Mode** / `IS_AUTHENTICATED_RECENTLY`).
   - Covers both the **Admin SPA** (`/api/*`) and the **front-end site** (intranet/section-restricted pages and previews).
   - **Strictly read-only**: allows only `GET`/`HEAD` plus exit, session-token exchange, and logout routes. All other mutations fail closed with `403` (`code: "impersonation_read_only"` on `/api/*`).
   - **Security invariants**:
     - No nested/chained impersonation, no self-impersonation, no deactivated target, no `ROLE_SYSTEM` target unless actor holds global `ROLE_SYSTEM`.
     - Bounded TTL (`60`–`3600` seconds, default `900`).
     - Server-side `impersonation_sessions` table stores only SHA-256 hashes of opaque `imp1_` activation tokens; `activated_at` enforces atomic one-time consumption on `POST /admin/impersonation/activate` (plus `impersonation_activate` CSRF token + `application/json` requirement).
     - `ImpersonationWebController::activate()` and `ImpersonationMainFirewallSubscriber` enforce `MfaAuthenticationGate::allowsFullyAuthenticatedUser()` and global `ROLE_SUPER_ADMIN` (rejecting MFA-pending proxy tokens).
     - `ImpersonationManager::resolveActiveSession()` re-verifies actor active status, global `ROLE_SUPER_ADMIN`, and `ROLE_SYSTEM` parity on every request (`actor_demoted` auto-closure).
     - Impersonated `ApiToken` (reused per session via `_iikiti_impersonation_api_token`) and `PostAuthenticationToken` (preserving site-scoped roles for `SiteRegistry::getCurrent()`) carry **empty** `authenticationProofs`, so Sudo Mode always fails closed.
     - `ImpersonationMainFirewallSubscriber` restores the original super-admin token on main-request `RESPONSE` (priority `200`) and `FINISH_REQUEST` so `_security_main` is never overwritten.
     - `ImpersonationResponseSubscriber` injects a CSP-safe `<style>` banner (zero inline `style="..."` attributes, using `preg_replace_callback()`) at priority `-5` before `SecurityHeadersSubscriber` (`-10`) and enforces `Cache-Control: private, no-store, max-age=0`, `CDN-Cache-Control: no-store`, and `Pragma: no-cache` at priority `-15`.
     - `AuditLogger` continues to attribute audit events to the **real super-admin actor** and records `context.impersonation`.

## API Reference

| Method & Path | Authorization | Description |
| --- | --- | --- |
| `GET /api/admin/security/permissions/matrix` | `ROLE_ADMIN` (site-scoped or global) | Visual ACL matrix with optional `siteId`, `userId`, `search`, `objectType`. |
| `POST /api/admin/security/permissions/explain` | `ROLE_ADMIN` (site-scoped or global) | Runs the 9-step read-only access decision trace. |
| `GET /api/admin/security/permissions/objects` | `ROLE_ADMIN` (site-scoped or global) | Autocomplete lookup for target objects in the selected site. |
| `GET /api/admin/security/impersonation/status` | `IS_AUTHENTICATED_FULLY` | Returns active impersonation context or `{ active: false }`. |
| `POST /api/admin/security/impersonation/start` | `ROLE_SUPER_ADMIN` + Sudo Mode | Creates an audited, time-boxed read-only impersonation session. |
| `POST /api/admin/security/impersonation/exit` | `IS_AUTHENTICATED_FULLY` | Ends the active impersonation session and revokes bound API tokens. |
| `GET /api/admin/security/impersonation/sessions` | `ROLE_SUPER_ADMIN` | Lists active and recent impersonation sessions. |
| `POST /api/admin/security/impersonation/sessions/{id}/revoke` | `ROLE_SUPER_ADMIN` + Sudo Mode | Revokes an active impersonation session server-side. |
| `POST /admin/impersonation/activate` | `main` firewall session | Activates a `View As` session in the browser cookie using the actor-bound `activationToken`. |
| `POST /admin/impersonation/exit` | `main` firewall session + CSRF | Exits the browser `View As` session and clears the session token cache. |

## Audit Actions

- `impersonation_started`
- `impersonation_ended`
- `impersonation_revoked`
