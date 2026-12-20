# `iikiti-ecommerce-gift-cards` — iikiti E-Commerce Gift Cards & Store Credit

Ledger-backed gift cards and store credit with PostgreSQL advisory locks, redeemable as checkout tenders.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-gift-cards --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-checkout`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
