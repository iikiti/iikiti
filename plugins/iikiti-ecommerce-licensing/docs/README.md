# `iikiti-ecommerce-licensing` — Software License Keys & Seat Entitlements

Opt-in, site-scoped first-party plugin providing cryptographic software license key issuance, seat/device activation enforcement, optional Ed25519 offline lease tokens, a public verification API, Admin UI management, and self-service customer portal controls.

## Installation & Activation

1. Enable dependencies for the site: `iikiti-ecommerce-core`, `iikiti-ecommerce-catalog`, `iikiti-ecommerce-checkout` (and optionally `iikiti-ecommerce-subscriptions` for recurring license sync).
2. Enable `iikiti-ecommerce-licensing` via Admin UI or CLI:
   ```bash
   php bin/console iikiti:plugin:enable iikiti-ecommerce-licensing --site=<site-id>
   ```
3. Run database migrations and rebuild frontend bundles (`bun run build`).
4. Configure license policies in **Admin → Software Licenses** (`#/ecommerce/licenses`).
5. Optionally add the **Portal: Software Licenses** (`portal_licenses`) block to your Customer Portal hub page.

## Key Format, Encryption & Rotation Safety

- **Key generation:** 100-bit CSPRNG Crockford Base32 (`PREFIX-XXXX-XXXX-XXXX-XXXX-XXXX`, 20 random characters). Input canonicalization strips whitespace/hyphens, uppercases, and normalizes `I`/`L` → `1` and `O` → `0`.
- **At-rest protection:**
  - `key_hash` and `machine_fingerprint_hash` use domain-separated HMAC-SHA256 subkeys derived via `hash_hkdf('sha256', $keyMaterial, 32, 'iikiti-ecommerce-licensing:<purpose>:' . $siteId)`. `hash_key_id` tracks the keyring key used on insert; lookups test candidate keys from `ApplicationKeyring::getKeyIds()` so keyring rotation never breaks existing licenses or device uniqueness.
  - `key_ciphertext` (license plaintext for authenticated owner reveal) and `private_key_ciphertext` (per-site Ed25519 signing key) are wrapped via `SecretsKeyring::wrap()` with explicit AAD and store `encryption_key_id` for `unwrap()`.
- **Offline Ed25519 leases:** When `offline_lease_ttl_seconds > 0` on a policy, `/activate` and `/verify` return a compact `<base64url(payload)>.<base64url(sig)>` Ed25519 token signed by the site's active key in `ecommerce_license_signing_keys`. Verify client-side against `GET /api/ecommerce/v1/licenses/public-keys` (`Cache-Control: public, max-age=300`).

## API Endpoints

- **Public Verification API (`/api/ecommerce/v1/licenses`):**
  - `POST /activate` (rate-limited `ecommerce_license_activate`, `private, no-store`)
  - `POST /verify` (rate-limited `ecommerce_license_verify`, `private, no-store`)
  - `POST /deactivate` (rate-limited `ecommerce_license_activate`, `private, no-store`)
  - `GET /public-keys` (Ed25519 JWKS-style keyset: `active` + `verify_only`)
- **Customer Self-Service API (`/api/ecommerce/v1/account/licenses`, `IS_AUTHENTICATED_FULLY`):**
  - `GET /` — masked summaries, seat counts, expiry, active devices
  - `POST /{id}/reveal` — owner-verified, rate-limited (`ecommerce_license_reveal`), audited (`ecom_lic_revealed`)
  - `POST /{id}/activations/{activationId}/deactivate` — owner-verified device seat release
- **Admin API (`/api/admin/ecommerce/licenses`, `ECOMMERCE_MANAGE`/`SUPPORT`):**
  - Policies CRUD, list/filter licenses, `POST /issue`, `POST /{id}/suspend`, `POST /{id}/reactivate`, `POST /{id}/revoke`, `PATCH /{id}/seats`, `POST /{id}/activations/{activationId}/deactivate`, `POST /signing-keys/rotate`.

## Lifecycle, Compliance & Visual Pipelines

- **Workflow (`ecommerce_license`):** `active`, `grace_period`, `suspended`, `expired`, `revoked`.
- **Events:** Idempotent issuance on `OrderPlacedEvent` (`orderState = 'paid'`) and `PaymentStateChangedEvent` (`toState = 'captured'`); automatic revocation on refund/void/self-cancel; optional sync with `SubscriptionLifecycleEvent`.
- **Order cancellation guard:** `LicenseOrderModificationGuard` blocks self-cancellation once any activation exists on the order.
- **Audit actions:** `ecom_lic_issued`, `ecom_lic_activated`, `ecom_lic_deactivated`, `ecom_lic_revoked`, `ecom_lic_suspended`, `ecom_lic_revealed`, `ecom_lic_key_rotated`, `ecom_lic_policy_saved`.
- **Visual Pipelines & Webhooks:** `ecommerce.license.issued`, `activated`, `deactivated`, `suspended`, `revoked`, `expired` (never emitting raw keys, hashes, or ciphertexts); actions `ecommerce.license.revoke` and `ecommerce.license.extend_expiry`.
- **Email senders & Outbound Registry:** `license_issued`, `license_revoked` (defaults to portal link; `include_key_in_email` is opt-in per policy).
