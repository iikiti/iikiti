# `iikiti-ecommerce-stripe` — iikiti E-Commerce Stripe

First-party Stripe payment & recurring billing gateway with SecretsApi credential encryption, dual-secret Stripe-Signature HMAC verification, and active-site-only CSP directives.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-stripe --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-payments`

## Capabilities

- `services`

## Privacy & External Endpoints

**External domains:**
- `js.stripe.com`
- `api.stripe.com`
- `hooks.stripe.com`

**Cookies:**
- `__stripe_mid` — Stripe.js fraud prevention and payment security.
- `__stripe_sid` — Stripe.js fraud prevention session identifier.

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
