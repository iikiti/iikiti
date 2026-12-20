# `iikiti-ecommerce-inventory` — iikiti E-Commerce Inventory

Multi-warehouse inventory tracking, append-only stock ledger, advisory-locked stock reservations, allocation strategies, and ERP/WMS sync SPI.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-inventory --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-catalog`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
