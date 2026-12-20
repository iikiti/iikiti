# `iikiti-ecommerce-tax-taxjar` — TaxJar Adapter

Official TaxJar v2 adapter plugin for [`iikiti-ecommerce-tax-providers`](../../iikiti-ecommerce-tax-providers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-providers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-tax-taxjar --site=<site-id>
```

## Credentials (`SecretsApi`)

Stored under `iikiti_ecommerce_tax_provider_credentials_taxjar` via `PUT /api/admin/ecommerce/tax-providers/credentials`:

- `api_token` — TaxJar API bearer token.

## Endpoints

- Sandbox: `https://api.sandbox.taxjar.com/v2`
- Production: `https://api.taxjar.com/v2`
  - `POST /taxes`
  - `POST /transactions/orders`
  - `DELETE /transactions/orders/{id}`
  - `POST /transactions/refunds`
  - `GET /categories` (connection test)
