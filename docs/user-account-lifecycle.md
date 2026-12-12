# User Account Lifecycle & Session Revocation

iikiti provides a core account lifecycle primitive (`iikiti\CMS\Security\UserDeactivationService`) used by the Admin API, CLI, and `iikiti-sso-scim` to deactivate/reactivate accounts and immediately revoke active sessions and API tokens.

## How Immediate Revocation Works

- `User` stores `account_status` (`active` | `deactivated`, defaulting to `active`), `deactivated_at`, `deactivation_source`, and `credentials_version` as `ObjectProperty` rows.
- **`CredentialsVersionRefreshListener`** listens on Symfony's `CheckRefreshedUserEvent` (priority `-100`, after `UserSiteContextSubscriber`) and marks the session user changed whenever `credentials_version` differs or `!isActive()`, immediately dropping native PHP sessions on the next request without disabling Symfony's built-in password/role/identifier checks.
- **`UserAccountChecker`** is registered on both the `main` and `api` firewalls and checks `$user->isActive()` in `checkPostAuth()` (preventing account-status enumeration on password forms while blocking password, SSO, WebAuthn, and `X-AUTH-TOKEN` authentication).
- **`ApiTokenManager::revokeForUser()`** deletes all active `ApiToken` rows for the user and flushes through the ORM.
- **Last-Super-Admin Guard:** `UserDeactivationService::deactivate()` refuses to deactivate the last active `ROLE_SUPER_ADMIN` or `ROLE_SYSTEM` holder.

## Admin API & Break-Glass CLI

- `POST /api/admin/users/{id}/deactivate` (`ROLE_ADMIN` + Sudo Mode)
- `POST /api/admin/users/{id}/reactivate` (`ROLE_ADMIN` + Sudo Mode)
- `POST /api/admin/users/{id}/revoke-sessions` (`ROLE_ADMIN` + Sudo Mode)
- `php bin/console iikiti:user:deactivate <id|username>`
- `php bin/console iikiti:user:reactivate <id|username>`

## Audit Actions

Core registers `user_deactivated`, `user_reactivated`, and `user_sessions_revoked` in `AuditLogEntry::ACTIONS`. Background jobs or workflows already queued as a deactivated user are out of scope for immediate cancellation.
