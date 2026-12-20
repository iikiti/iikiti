# `iikiti-ecommerce-tax-avalara` — Avalara AvaTax Adapter

Official Avalara AvaTax v2 adapter plugin for [`iikiti-ecommerce-tax-providers`](../../iikiti-ecommerce-tax-providers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-providers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-avalara --site=<site-id>
```

## Credentials (`SecretsApi`)

Stored under `iikiti_ecommerce_tax_provider_credentials_avalara_avatax` via `PUT /api/admin/ecommerce/tax-providers/credentials`:

- `account_id` — Avalara account ID.
- `license_key` — Avalara license key.

Optional non-secret provider option in `providerOptions`: `companyCode` (defaults to `DEFAULT`).

## Endpoints

- Sandbox: `https://sandbox-rest.avatax.com/api/v2`
- Production: `https://rest.avatax.com/api/v2`
  - `POST /transactions/create` (`SalesOrder` quote / `SalesInvoice` commit)
  - `POST /companies/{companyCode}/transactions/{code}/void`
  - `GET /utilities/ping` (connection test)
