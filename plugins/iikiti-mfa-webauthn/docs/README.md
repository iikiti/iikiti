# Passkeys & WebAuthn (`iikiti-mfa-webauthn`)

`iikiti-mfa-webauthn` adds WebAuthn / FIDO2 Passkeys and hardware security keys to iikiti, supporting both:

1. **Second-factor MFA** via `MfaFactorProviderInterface` (`key: webauthn`, `proofKey: webauthn_verified`).
2. **Passwordless discoverable-credential sign-in** on `/login` via `WebauthnPasskeyAuthenticator`.

## Requirements & Configuration

- **HTTPS**: WebAuthn requires a secure context (`https://`, or `http://localhost` in development).
- **Relying Party ID (`IIKITI_WEBAUTHN_RP_ID`)**: Optional environment variable to pin a shared registrable domain (e.g., `example.com`) across subdomains. When omitted, the current request host is used.

## Endpoints

### Passwordless & MFA (`firewall: 'main'`)
- `POST /api/auth/webauthn/login/options` — issues discoverable-credential `PublicKeyCredentialRequestOptions` (`userVerification: required`, CSRF-protected).
- `POST /api/auth/webauthn/login/verify` — verifies assertion via `WebauthnPasskeyAuthenticator`, attaches RFC 8176 proofs (`HARDWARE_KEY`, `USER_VERIFICATION`, `MULTIPLE_FACTORS`), and signs the user in.
- `POST /api/auth/webauthn/mfa/options` — issues MFA challenge options for a user with a pending `AuthenticationToken`.

### Passkey Management (`IS_AUTHENTICATED_FULLY`)
- `GET /api/auth/webauthn/credentials` — list active passkeys for the current user.
- `POST /api/auth/webauthn/register/options` — generate registration options (requires Sudo Mode).
- `POST /api/auth/webauthn/register/verify` — verify attestation and store credential (requires Sudo Mode).
- `PATCH /api/auth/webauthn/credentials/{id}` — rename passkey label.
- `DELETE /api/auth/webauthn/credentials/{id}` — revoke passkey (requires Sudo Mode; blocks removing the last passkey if `webauthn` is the user's sole enabled MFA method).

### Admin Recovery (`ROLE_SITE_MANAGER` + Sudo Mode)
- `GET /api/admin/webauthn/users/{userId}/credentials`
- `DELETE /api/admin/webauthn/credentials/{id}`
- CLI: `php bin/console iikiti:webauthn:list [--user-id=ID]` and `php bin/console iikiti:webauthn:revoke <credentialId>`.

## Security Notes
- Challenges are 32 random bytes, single-use (consumed atomically), and expire after 300 seconds.
- Clone detection rejects assertions where `signCount` fails to advance when previously non-zero and logs `webauthn_clone_detected`.
- Revoking a passkey changes the MFA policy fingerprint (`MfaFactorContextContributorInterface`), invalidating any stale in-flight MFA challenge.
