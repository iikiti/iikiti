# `iikiti-ecommerce-tax-stripe` — Stripe Tax Adapter

Official Stripe Tax adapter plugin for [`iikiti-ecommerce-tax-providers`](../../iikiti-ecommerce-tax-providers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-providers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-stripe --site=<site-id>
```

## Credentials (`SecretsApi`)

Stored under `iikiti_ecommerce_tax_provider_credentials_stripe_tax` via `PUT /api/admin/ecommerce/tax-providers/credentials`:

- `secret_key` — Stripe secret key (`sk_test_*` / `sk_live_*`).

## Endpoints

- Production/Test: `https://api.stripe.com/v1`
  - `POST /tax/calculations`
  - `POST /tax/transactions/create_from_calculation` (`Idempotency-Key`)
  - `POST /tax/transactions/create_reversal` (full and partial reversals)
  - `GET /tax/settings` (connection test)
