# Site Extraction into a Standalone Application

`src/Transfer/Extraction/` enables extracting an individual site into a fresh,
self-contained iikiti installation while preserving cross-environment UUIDs.

## Security guarantees

- **Signed + sealed-box encryption (`SiteExtractionBundleCrypto`):** encrypted
  with a fresh random data key sealed to the recipient install's X25519 public
  key and signed with the source instance's dedicated `INSTANCE_SIGNING_KEY`
  (Ed25519, strictly separate from `BACKUP_SIGNING_KEY`).
- **Auth artifact stripping (`ExtractionUserSanitizer`):** preserves user profile
  and password hash, strips MFA secrets, WebAuthn credentials, API tokens,
  sessions, and connected-account tokens, and sets
  `requires_mfa_reenrollment = true` for every extracted user.
- **Fail-closed adoption guard (`SiteAdoptionGuard`):** refuses non-empty target
  installations, missing plugins (unless `--skip-plugin` is passed), and schema
  version mismatches before writing any rows.

## Commands

- `php bin/console iikiti:site:adopt --init-key` — generate recipient X25519 keypair once.
- `php bin/console iikiti:site:adopt <bundle> --source-key=<ed25519-pub> [--skip-plugin=<slug>]`
