# `iikiti-ecommerce-tax-providers` — Live Tax Engines & EU/UK VAT Validation

Foundation plugin providing the `LiveTaxAdapterInterface` SPI, automated EU VIES & UK HMRC VAT ID reverse-charge validation, encrypted per-site credentials via `SecretsApi`, and async commit/void/partial-refund lifecycle tracking.

## Adapter Plugins

Each live tax engine ships as its own opt-in plugin so third-party developers can add providers using the same SPI:

- `iikiti-ecommerce-tax-stripe` (`stripe_tax`) — Stripe Tax calculations, commits (`Idempotency-Key`), and full/partial reversals.
- `iikiti-ecommerce-tax-avalara` (`avalara_avatax`) — Avalara AvaTax v2 `SalesOrder`/`SalesInvoice` and voids.
- `iikiti-ecommerce-tax-taxjar` (`taxjar`) — TaxJar v2 `/taxes`, `/transactions/orders`, and `/transactions/refunds`.

## Enable & Configure

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-providers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-stripe --site=<site-id>
```

Configure the active provider, fallback policy (`fail_closed` [default, returns HTTP `503` at checkout] or `fallback_local`), async transaction commit toggle, and EU/UK VAT reverse-charge settings at `/ecommerce/tax-providers` or via `PUT /api/admin/ecommerce/tax-providers/config`.

Credentials are stored exclusively in `SecretsApi` on the `Site` object (`PUT /api/admin/ecommerce/tax-providers/credentials`).

## Visual Pipelines

- Triggers: `ecommerce.tax.vat_validated`, `ecommerce.tax.transaction_committed`, `ecommerce.tax.transaction_failed`
- Actions: `ecommerce.tax.retry_commit`
