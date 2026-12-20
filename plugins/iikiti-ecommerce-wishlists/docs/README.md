# `iikiti-ecommerce-wishlists` — iikiti E-Commerce Wishlists & Back-in-Stock Alerts

Customer saved wishlists plus automated restock notifications triggered by iikiti-ecommerce-inventory ledger events.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-wishlists --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-catalog`
- `iikiti-ecommerce-inventory`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Privacy & External Endpoints

**Cookies:**
- `iikiti_wishlist` — Persists guest wishlist across sessions

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
